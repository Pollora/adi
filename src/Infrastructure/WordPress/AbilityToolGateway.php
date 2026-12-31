<?php

declare(strict_types=1);

namespace Pollora\Adi\Infrastructure\WordPress;

use Closure;
use Pollora\Adi\AgentRegistry;
use Pollora\Adi\Domain\Change\Change;
use Pollora\Adi\Domain\Change\ChangeStatus;
use Pollora\Adi\Domain\Change\RecordedChange;
use Pollora\Adi\Domain\Exception\AgentAccountException;
use Pollora\Adi\Domain\Port\CallReview;
use Pollora\Adi\Domain\Port\ChangePreview;
use Pollora\Adi\Domain\Port\ChangesetApplication;
use Pollora\Adi\Domain\Port\ChangesetStore;
use Pollora\Adi\Domain\Port\PendingChangesets;
use Pollora\Adi\Domain\Port\PublicationCheck;
use Pollora\Adi\Domain\Port\Simulation;
use Pollora\Adi\Domain\Port\ToolGateway;
use Pollora\Adi\Domain\Run\Run;
use Pollora\Adi\Domain\Tool\ToolCall;
use Pollora\Adi\Domain\Tool\ToolDefinition;
use Pollora\Adi\Domain\Tool\ToolEffect;
use Pollora\Adi\Domain\Tool\ToolResult;
use Throwable;
use WP_Ability;
use WP_Error;
use WP_Post;
use WP_User;

/**
 * Offers the abilities of the site to a model, and runs them as the agent user.
 *
 * A call goes through when the agent declares the ability and the ability's own
 * permission check accepts the agent user. A run someone asked for is also held
 * to that person's rights: the check must accept them too, and while the ability
 * runs the agent user has no capability they lack.
 *
 * An ability whose class can tell what it would change has each write recorded in
 * a changeset. Such a class extends WP_Ability, given as `ability_class`, with:
 *
 *     // What this call would change, without writing anything.
 *     public function preview(mixed $input): array|WP_Error
 *     // list<array{type: string, id: ?string, before: ?array, after: ?array, reversible?: bool}>
 *
 *     // The same fields of an object as they are now, or null when it is gone.
 *     public function state(string $type, string $id, array $fields): ?array
 *
 *     // The id of what a call created, read from what it answered.
 *     public function createdId(mixed $result): ?string
 *
 *     // Put `before` back, or remove the object when it is null. Undoing needs it.
 *     public function restore(string $type, string $id, ?array $before): true|WP_Error
 *
 * A class that has `restore` without always being able to use it says so through
 * `restorable(): bool`, as that of pollora/abilities does.
 *
 * A change whose `after` holds a `post_status` or a `status` a visitor could see
 * publishes, and waits for a person.
 *
 * A write without the first three cannot be undone, always waits for a person, and
 * is written down with nothing of what it changed. Without `restore`, it waits for
 * a person too, and its changes are written down as final.
 *
 * A dry run only calls preview(), and keeps what it says as pending changes. A write
 * that could not be undone is not proposed.
 */
final class AbilityToolGateway implements CallReview, ChangePreview, ChangesetApplication, PublicationCheck, Simulation, ToolGateway
{
    /** Statuses a visitor never sees. Any other one, known or not, is taken for a publication. */
    private const array HIDDEN_STATUSES = ['', 'auto-draft', 'draft', 'inherit', 'pending', 'trash'];

    private const string CHANGED = 'What it would change is not what was proposed: the site changed since the simulation, or an earlier change did. Simulate again.';

    private const string WOULD_FILTER = 'Saving this would also remove content the call does not change, because the agent user may not save unfiltered HTML. Nothing was done: a person has to edit it.';

    /** The columns WordPress filters on save, with the other names an ability may give them. */
    private const array FILTERED_FIELDS = [
        'post_title' => ['title'],
        'post_content' => ['content', 'description'],
        'post_excerpt' => ['excerpt', 'caption'],
    ];

    private const string NOT_SIMULABLE = 'This call cannot be simulated, since it could not be undone. Nothing was done.';

    /**
     * @param  int  $maxResultBytes  Longer results are cut before going back to the model, which pays for every byte.
     */
    public function __construct(
        private readonly AgentRegistry $agents,
        private readonly AgentAccount $account = new AgentAccount,
        private readonly int $maxResultBytes = 16_000,
        private ?ChangesetStore $changesets = null,
    ) {}

    /**
     * {@inheritDoc}
     */
    public function describe(array $abilities): array
    {
        $tools = [];

        foreach ($abilities as $name) {
            $ability = wp_has_ability($name) ? wp_get_ability($name) : null;

            if (! $ability instanceof WP_Ability) {
                continue;
            }

            $meta = $ability->get_meta();
            $effect = $this->effectOf((array) ($meta['annotations'] ?? []));

            $tools[] = new ToolDefinition(
                $name,
                $ability->get_description(),
                $ability->get_input_schema(),
                $effect,
                reversible: $effect === ToolEffect::Reads || ($this->previews($ability) && $this->restores($ability)),
                // Anything but false: an ability that says more than yes or no is not taken at its word.
                untrusted: ($meta['untrusted'] ?? false) !== false,
            );
        }

        return $tools;
    }

    /**
     * {@inheritDoc}
     */
    public function execute(ToolCall $call, Run $run): ToolResult
    {
        return $this->guarded($call, $run, function (WP_Ability $ability, mixed $input) use ($call, $run): ToolResult {
            $effect = $this->effectOf((array) ($ability->get_meta()['annotations'] ?? []));

            return match (true) {
                $effect === ToolEffect::Reads => $this->result($call, $ability->execute($input)),
                $this->previews($ability) => $this->recorded($ability, $call, $run, $input, $effect),
                default => $this->unforeseen($ability, $call, $run, $input),
            };
        });
    }

    /**
     * {@inheritDoc}
     *
     * Each call is read against the site as it is, not as the calls proposed before it
     * would leave it: one that touches what another already changes is refused.
     */
    public function simulate(ToolCall $call, Run $run): ToolResult
    {
        return $this->guarded($call, $run, fn (WP_Ability $ability, mixed $input): ToolResult => $this->proposed($ability, $call, $run, $input));
    }

    /**
     * {@inheritDoc}
     *
     * The person is asked first, as themselves, then the agent, as when the call runs.
     */
    public function refusalOfEdit(ToolCall $call, Run $run, int $editorId): ?string
    {
        $ability = wp_has_ability($call->ability) ? wp_get_ability($call->ability) : null;

        if (! $ability instanceof WP_Ability) {
            return 'This ability is not available on this site.';
        }

        $previous = get_current_user_id();
        $input = $call->arguments === [] && $ability->get_input_schema() === [] ? null : $call->arguments;

        try {
            wp_set_current_user($editorId);

            if ($this->permissionOf($ability, $input) !== true) {
                return 'You are not allowed to do this yourself.';
            }
        } catch (Throwable) {
            return 'Your right to do this could not be checked.';
        } finally {
            wp_set_current_user($previous);
        }

        return $this->guarded($call, $run, function (WP_Ability $ability, mixed $input) use ($call): ToolResult {
            $refused = $this->previews($ability) ? $this->plan($ability, $input) : $this->checked($ability, $input)['refused'];

            return match (true) {
                $refused instanceof WP_Error => ToolResult::failure($call, $refused->get_error_message()),
                is_string($refused) => ToolResult::failure($call, $refused),
                default => ToolResult::success($call, null),
            };
        })->error;
    }

    /**
     * {@inheritDoc}
     *
     * Read from preview() as the agent user, held to the rights of who asked.
     */
    public function preview(ToolCall $call, Run $run): ?array
    {
        if (! $call->readable || ! $this->agents->has($run->agentId) || ! $this->agents->get($run->agentId)->mayUse($call->ability)) {
            return null;
        }

        $ability = wp_has_ability($call->ability) ? wp_get_ability($call->ability) : null;

        if (! $ability instanceof WP_Ability || ! $this->previews($ability)) {
            return null;
        }

        try {
            return $this->asAgent($ability, $call, $run, function (mixed $input) use ($ability): ?array {
                $plan = $this->plan($ability, $input);

                return is_array($plan) ? $plan : null;
            });
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * {@inheritDoc}
     *
     * Read from what preview() says, as the agent user. A call that would be refused
     * publishes nothing; one without preview() waits for a person anyway.
     */
    public function publishes(ToolCall $call, Run $run): bool
    {
        if (! $call->readable || ! $this->agents->has($run->agentId) || ! $this->agents->get($run->agentId)->mayUse($call->ability)) {
            return false;
        }

        $ability = wp_has_ability($call->ability) ? wp_get_ability($call->ability) : null;

        if (! $ability instanceof WP_Ability || ! $this->previews($ability)) {
            return false;
        }

        try {
            return $this->asAgent($ability, $call, $run, function (mixed $input) use ($ability): bool {
                $plan = $this->plan($ability, $input);

                // Changes that cannot be read may hide anything.
                return $plan === null || (is_array($plan) && array_filter($plan, $this->publication(...)) !== []);
            }) ?? false;
        } catch (AgentAccountException) {
            return false;
        } catch (Throwable) {
            return true;
        }
    }

    /**
     * {@inheritDoc}
     */
    public function refusal(ToolCall $call, Run $run, array $proposed): ?string
    {
        return $this->guarded($call, $run, function (WP_Ability $ability, mixed $input) use ($call, $proposed): ToolResult {
            $changes = $this->stillProposed($ability, $input, $proposed);

            return is_string($changes) ? ToolResult::failure($call, $changes) : ToolResult::success($call, null);
        })->error;
    }

    /**
     * {@inheritDoc}
     */
    public function apply(ToolCall $call, Run $run, array $proposed): ToolResult
    {
        return $this->guarded($call, $run, function (WP_Ability $ability, mixed $input) use ($call, $proposed): ToolResult {
            $changes = $this->stillProposed($ability, $input, $proposed);
            $store = $this->changesetStore();

            if (is_string($changes)) {
                return ToolResult::failure($call, $changes);
            }

            if (! $store instanceof PendingChangesets || ! $store->claim(array_map(static fn (RecordedChange $change): int => $change->id, $proposed))) {
                return ToolResult::failure($call, 'This change is no longer waiting to be applied.');
            }

            $recorded = [];

            foreach ($proposed as $rank => $change) {
                $recorded[$change->id] = $changes[$rank];
            }

            return $this->performed($ability, $call, $input, $store, $recorded);
        });
    }

    /**
     * What the call would change now, when it is what was proposed; otherwise why not.
     *
     * @param  non-empty-list<RecordedChange>  $proposed
     * @return list<Change>|string
     */
    private function stillProposed(WP_Ability $ability, mixed $input, array $proposed): array|string
    {
        if (! $this->previews($ability) || ! $this->restores($ability)) {
            return 'It could not be undone any more.';
        }

        $changes = $this->plan($ability, $input);

        if ($changes instanceof WP_Error) {
            return sprintf('The ability refused (%s).', (string) $changes->get_error_code());
        }

        if (is_string($changes)) {
            return $changes;
        }

        if ($changes === null || count($changes) !== count($proposed)) {
            return self::CHANGED;
        }

        foreach ($proposed as $rank => $recorded) {
            $was = $recorded->change;
            $is = $changes[$rank];

            // Both sides: before tells the object did not move, after that what runs is what was read.
            if (! $was instanceof Change || ! $is->reversible || $is->type !== $was->type || $is->objectId !== $was->objectId
                || $this->stored($is->before) !== $this->stored($was->before) || $this->stored($is->after) !== $this->stored($was->after)) {
                return self::CHANGED;
            }
        }

        return $changes;
    }

    /**
     * The fingerprint of a state as it reads once stored.
     *
     * @param  array<array-key, mixed>|null  $state
     */
    private function stored(?array $state): string
    {
        /** @var array{state: array<array-key, mixed>|null} $read */
        $read = Json::decode(Json::encode(['state' => $state]));

        return Change::fingerprint($read['state']);
    }

    /**
     * Do the work of a call, once it may be done, as the agent user.
     *
     * @param  Closure(WP_Ability, mixed): ToolResult  $work
     */
    private function guarded(ToolCall $call, Run $run, Closure $work): ToolResult
    {
        // The caller checks this too. A tool that writes to a site is worth asking twice.
        if (! $this->agents->has($run->agentId) || ! $this->agents->get($run->agentId)->mayUse($call->ability)) {
            return ToolResult::failure($call, 'This agent may not use this ability.');
        }

        if (! $call->readable) {
            return ToolResult::failure($call, 'The arguments of this call could not be read.');
        }

        $ability = wp_has_ability($call->ability) ? wp_get_ability($call->ability) : null;

        if (! $ability instanceof WP_Ability) {
            return ToolResult::failure($call, 'This ability is not available on this site.');
        }

        // Asked again at each call: a developer may stop offering an ability at any time.
        if ($this->agents->isAuthored($run->agentId) && ! WpAbilityCatalog::isOffered($ability)) {
            return ToolResult::failure($call, 'This agent may not use this ability.');
        }

        try {
            return $this->asAgent($ability, $call, $run, static fn (mixed $input): ToolResult => $work($ability, $input))
                ?? ToolResult::failure($call, 'The person who asked for this run is not allowed to do this.');
        } catch (AgentAccountException) {
            return ToolResult::failure($call, 'This site has no user to run the ability as.');
        } catch (Throwable) {
            // The message may hold a query, a path or a key: none of it goes to the model.
            return ToolResult::failure($call, 'The ability stopped on an error.');
        }
    }

    private function publication(Change $change): bool
    {
        foreach (['post_status', 'status'] as $field) {
            if (array_key_exists($field, $change->after ?? []) && ! in_array($change->after[$field], self::HIDDEN_STATUSES, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Do some work on an ability as the agent user, held to the rights of who asked
     * for the run, then give the request back its user.
     *
     * @template T
     *
     * @param  Closure(mixed): T  $work  Given the input of the call.
     * @return T|null Null, the work not done, when who asked may not do this.
     *
     * @throws AgentAccountException
     */
    private function asAgent(WP_Ability $ability, ToolCall $call, Run $run, Closure $work): mixed
    {
        // An ability without an input schema refuses any input, even an empty one.
        $input = $call->arguments === [] && $ability->get_input_schema() === [] ? null : $call->arguments;
        $previousUser = get_current_user_id();
        $ceiling = null;

        try {
            $agentUser = $this->account->id($run->agentId);

            if ($run->initiatedBy !== null && $run->initiatedBy !== $agentUser) {
                wp_set_current_user($run->initiatedBy);

                if ($this->permissionOf($ability, $input) !== true) {
                    return null;
                }

                $ceiling = $this->ceiling($agentUser, $run->initiatedBy);
                add_filter('user_has_cap', $ceiling, PHP_INT_MAX, 4);
            }

            wp_set_current_user($agentUser);

            return $work($input);
        } finally {
            if ($ceiling instanceof Closure) {
                remove_filter('user_has_cap', $ceiling, PHP_INT_MAX);
            }

            wp_set_current_user($previousUser);
        }
    }

    /**
     * @param  array<array-key, mixed>  $annotations
     */
    private function effectOf(array $annotations): ToolEffect
    {
        return ToolEffect::fromAnnotations(
            isset($annotations['readonly']) ? (bool) $annotations['readonly'] : null,
            isset($annotations['destructive']) ? (bool) $annotations['destructive'] : null,
        );
    }

    /**
     * Whether the class of the ability can tell what it would change, and read it back.
     */
    private function previews(WP_Ability $ability): bool
    {
        return is_callable([$ability, 'preview']) && is_callable([$ability, 'state']) && is_callable([$ability, 'createdId']);
    }

    /**
     * Whether what it wrote can be put back.
     */
    private function restores(WP_Ability $ability): bool
    {
        if (! is_callable([$ability, 'restore'])) {
            return false;
        }

        $restorable = [$ability, 'restorable'];

        return ! is_callable($restorable) || $restorable() === true;
    }

    /**
     * Make a write nobody can foresee: all a changeset says is that it was made.
     */
    private function unforeseen(WP_Ability $ability, ToolCall $call, Run $run, mixed $input): ToolResult
    {
        // execute() makes these checks too, but a change written down for a refused call
        // would read as a write nobody can undo.
        $refused = $this->checked($ability, $input)['refused'];

        if ($refused !== null) {
            return $refused instanceof WP_Error ? $this->result($call, $refused) : ToolResult::failure($call, $refused);
        }

        $store = $this->changesetStore();
        $id = $store->begin($run->id, $call, 0, null);
        // An exception leaves it as applying: nobody knows what was done.
        $result = $ability->execute($input);

        $this->completed($store, $id, $result instanceof WP_Error ? ChangeStatus::Failed : ChangeStatus::Applied);

        return $this->result($call, $result);
    }

    /**
     * Keep what a call would change as pending, all of it or none.
     */
    private function proposed(WP_Ability $ability, ToolCall $call, Run $run, mixed $input): ToolResult
    {
        if (! $this->previews($ability) || ! $this->restores($ability)) {
            return ToolResult::failure($call, self::NOT_SIMULABLE);
        }

        $store = $this->changesetStore();

        if (! $store instanceof PendingChangesets) {
            return ToolResult::failure($call, 'This site cannot keep what a simulation proposes. Nothing was done.');
        }

        $changes = $this->plan($ability, $input);

        if ($changes instanceof WP_Error) {
            return $this->result($call, $changes);
        }

        if (is_string($changes)) {
            return ToolResult::failure($call, $changes);
        }

        if ($changes === null) {
            return ToolResult::failure($call, 'The ability could not say what it would change. Nothing was done.');
        }

        if (array_filter($changes, static fn (Change $change): bool => ! $change->reversible) !== []) {
            return ToolResult::failure($call, self::NOT_SIMULABLE);
        }

        if ($this->overlaps($store, $run->id, $changes)) {
            return ToolResult::failure($call, 'An earlier call of this simulation already changes this, and it is not written yet. Make both changes in one call, or leave this one out.');
        }

        $proposed = [];

        try {
            foreach ($changes as $rank => $change) {
                $proposed[] = $store->propose($run->id, $call, $rank, $change);
            }
        } catch (Throwable $error) {
            // Half a call must not be left to apply.
            $store->discard($proposed);

            throw $error;
        }

        $content = ['dry_run' => true, 'done' => false, 'proposed' => true];

        if (array_filter($changes, static fn (Change $change): bool => $change->objectId === null) !== []) {
            $content['note'] = 'Nothing was created: there is no id to use in another call.';
        }

        return ToolResult::success($call, $content);
    }

    /**
     * Whether a pending change of the run already touches a field one of these does.
     *
     * @param  list<Change>  $changes
     */
    private function overlaps(ChangesetStore $store, string $runId, array $changes): bool
    {
        foreach ($store->of($runId) as $recorded) {
            $pending = $recorded->change;

            if ($recorded->status !== ChangeStatus::Pending || ! $pending instanceof Change || $pending->objectId === null) {
                continue;
            }

            foreach ($changes as $change) {
                if ($change->type !== $pending->type || $change->objectId !== $pending->objectId) {
                    continue;
                }

                // A removal, on either side, touches every field. A change of status comes with the
                // others too: saving an object moves values a publication was read with, such as the
                // date of a draft, and the second call could then not be applied.
                if ($change->after === null || $pending->after === null || array_intersect_key($change->after, $pending->after + ['post_status' => true, 'status' => true]) !== []) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Say how a change went. The write is made: a failure here must not fail the
     * call, which the model would then try again.
     *
     * @param  array<array-key, mixed>|null  $after
     */
    private function completed(ChangesetStore $store, int $id, ChangeStatus $status, ?string $objectId = null, ?array $after = null): void
    {
        try {
            $store->complete($id, $status, $objectId, $after);
        } catch (Throwable $error) {
            $this->log($id, $error);
        }
    }

    private function log(int $id, Throwable $error): void
    {
        error_log(sprintf('adi: change %d could not be read back (%s at %s:%d)', $id, $error::class, $error->getFile(), $error->getLine()));
    }

    /**
     * Make a write with its changeset: written down first, then read back.
     */
    private function recorded(WP_Ability $ability, ToolCall $call, Run $run, mixed $input, ToolEffect $effect): ToolResult
    {
        $changes = $this->plan($ability, $input);

        if ($changes instanceof WP_Error) {
            return $this->result($call, $changes);
        }

        if (is_string($changes)) {
            return ToolResult::failure($call, $changes);
        }

        if ($changes === null) {
            return ToolResult::failure($call, 'The ability could not say what it would change, so it was not run.');
        }

        if (! $this->restores($ability)) {
            // Announced as final, and approved as such: recorded that way, not refused.
            $changes = array_map(static fn (Change $change): Change => new Change($change->type, $change->objectId, $change->before, $change->after, false), $changes);
        } elseif ($effect === ToolEffect::Writes && array_filter($changes, static fn (Change $change): bool => ! $change->reversible) !== []) {
            // It was let through without a person, as a write that can be undone.
            return ToolResult::failure($call, 'This call cannot be undone, and its ability does not declare itself destructive: it was not run.');
        }

        $store = $this->changesetStore();
        $recorded = [];

        try {
            foreach ($changes as $rank => $change) {
                $recorded[$store->begin($run->id, $call, $rank, $change)] = $change;
            }
        } catch (Throwable $error) {
            // Nothing will run: what was already written down did not happen.
            foreach ($recorded as $id => $change) {
                $this->completed($store, $id, ChangeStatus::Failed, $change->objectId, $change->before);
            }

            throw $error;
        }

        return $this->performed($ability, $call, $input, $store, $recorded);
    }

    /**
     * Run the ability for changes already written down, and read them back.
     *
     * @param  array<int, Change>  $recorded  By the id of their record.
     */
    private function performed(WP_Ability $ability, ToolCall $call, mixed $input, ChangesetStore $store, array $recorded): ToolResult
    {
        $this->keepRevisions($recorded);
        $result = null;
        $answered = false;

        try {
            $result = $ability->execute($input);
            $answered = true;
        } finally {
            // Read back even after a failure: part of the change may have been made.
            $this->readBack($ability, $store, $recorded, $result, $answered);
        }

        return $this->result($call, $result);
    }

    /**
     * Keep a WordPress revision of each post about to change: a post never updated has
     * none of what it first held. One that cannot be made does not stop the write.
     *
     * @param  array<int, Change>  $recorded
     */
    private function keepRevisions(array $recorded): void
    {
        $posts = [];

        foreach ($recorded as $change) {
            if ($change->type === 'post' && $change->objectId !== null && $change->before !== null) {
                $posts[(int) $change->objectId] = true;
            }
        }

        foreach (array_keys($posts) as $post) {
            try {
                if (function_exists('wp_save_post_revision')) {
                    wp_save_post_revision($post);
                }
            } catch (Throwable $error) {
                error_log(sprintf('adi: no revision of post %d could be kept (%s)', $post, $error::class));
            }
        }
    }

    /**
     * Keep the state each object ended in, whatever preview() had foreseen: filters may
     * change what is saved. A change that cannot be read back stays as applying.
     *
     * @param  array<int, Change>  $recorded  By the id of their record.
     * @param  bool  $answered  False when the ability threw: what it did is not known.
     */
    private function readBack(WP_Ability $ability, ChangesetStore $store, array $recorded, mixed $result, bool $answered): void
    {
        $state = [$ability, 'state'];
        $createdId = [$ability, 'createdId'];
        assert(is_callable($state) && is_callable($createdId));
        $succeeded = $answered && ! $result instanceof WP_Error;

        foreach ($recorded as $id => $change) {
            try {
                $objectId = $change->objectId;

                if ($objectId === null && $succeeded) {
                    $created = $createdId($result);
                    $objectId = is_scalar($created) ? (string) $created : null;
                }

                // A creation that threw or said nothing of what it made stays as applying.
                if ($objectId === null && ($succeeded || ! $answered)) {
                    continue;
                }

                $fields = array_keys($change->after ?? $change->before ?? []);
                $after = $objectId === null ? null : $state($change->type, $objectId, $fields);

                $this->completed($store, $id, $succeeded ? ChangeStatus::Applied : ChangeStatus::Failed, $objectId, is_array($after) ? $after : null);
            } catch (Throwable $error) {
                $this->log($id, $error);
            }
        }
    }

    /**
     * The input of a call as the ability would take it, or why it would not: its
     * schema, then what the current user may do.
     *
     * @return array{input: mixed, refused: WP_Error|string|null}
     */
    private function checked(WP_Ability $ability, mixed $input): array
    {
        // Since WordPress 7.2, callbacks expect prepared input.
        $prepared = version_compare(wp_get_wp_version(), '7.2', '>=') ? $ability->prepare_input($input) : $ability->normalize_input($input);

        if ($prepared instanceof WP_Error) {
            return ['input' => null, 'refused' => $prepared];
        }

        $valid = $ability->validate_input($prepared);

        if ($valid instanceof WP_Error) {
            return ['input' => null, 'refused' => $valid];
        }

        if ($ability->check_permissions($prepared) !== true) {
            return ['input' => null, 'refused' => 'The agent user is not allowed to do this.'];
        }

        return ['input' => $prepared, 'refused' => null];
    }

    /**
     * What a call would change, after the checks of execute(), which preview() passes none of.
     *
     * @return list<Change>|WP_Error|string|null A string says why the call is refused; null,
     *                                           that the answer of preview() is not what was asked.
     */
    private function plan(WP_Ability $ability, mixed $input): array|WP_Error|string|null
    {
        $prepared = $this->checked($ability, $input);

        if ($prepared['refused'] !== null) {
            return $prepared['refused'];
        }

        $prepared = $prepared['input'];

        $preview = [$ability, 'preview'];
        assert(is_callable($preview));
        $planned = $preview($prepared);

        if ($planned instanceof WP_Error) {
            return $planned;
        }

        $changes = $this->changes($planned);

        if (array_filter($changes ?? [], $this->losesUntouchedContent(...)) !== []) {
            return self::WOULD_FILTER;
        }

        return $changes;
    }

    /**
     * Whether saving a post for this change would strip HTML from a field it leaves alone.
     *
     * WordPress filters every column of a post saved by a user without unfiltered_html:
     * an embed an administrator wrote would be lost, unseen in the preview and not
     * brought back by undoing, which knows only the fields of the change.
     */
    private function losesUntouchedContent(Change $change): bool
    {
        if (! in_array($change->type, ['post', 'page', 'attachment', 'media'], true) || $change->objectId === null || $change->after === null || ! function_exists('sanitize_post_field') || current_user_can('unfiltered_html')) {
            return false;
        }

        $post = get_post((int) $change->objectId);

        if (! $post instanceof WP_Post) {
            return false;
        }

        foreach (self::FILTERED_FIELDS as $field => $aliases) {
            if (array_intersect_key($change->after, array_flip([$field, ...$aliases])) !== []) {
                continue;
            }

            $stored = (string) $post->{$field};
            $saved = wp_unslash(sanitize_post_field($field, wp_slash($stored), $post->ID, 'db'));

            if (! is_string($saved) || $this->markup($saved) !== $this->markup($stored)) {
                return true;
            }
        }

        return false;
    }

    /** HTML without what filtering rewrites and keeps: entities, and spacing inside tags. */
    private function markup(string $html): string
    {
        return (string) preg_replace('~\s*/?>~', '>', html_entity_decode($html, ENT_QUOTES | ENT_HTML5));
    }

    /**
     * @return list<Change>|null Null when the answer of preview() is not what was asked.
     */
    private function changes(mixed $planned): ?array
    {
        if (! is_array($planned) || $planned === []) {
            return null;
        }

        $changes = [];

        foreach ($planned as $change) {
            if (! is_array($change) || ! is_string($change['type'] ?? null) || $change['type'] === '') {
                return null;
            }

            $id = $change['id'] ?? null;
            $before = $change['before'] ?? null;
            $after = $change['after'] ?? null;

            if (($id !== null && ! is_scalar($id)) || ($before !== null && ! is_array($before)) || ($after !== null && ! is_array($after))) {
                return null;
            }

            $changes[] = new Change($change['type'], $id === null ? null : (string) $id, $before, $after, (bool) ($change['reversible'] ?? true));
        }

        return $changes;
    }

    private function changesetStore(): ChangesetStore
    {
        global $wpdb;

        return $this->changesets ??= new WpdbChangesetStore($wpdb);
    }

    /**
     * What the ability answers to the current user about this input, prepared as execute() would.
     */
    private function permissionOf(WP_Ability $ability, mixed $input): mixed
    {
        // Since WordPress 7.2, permission callbacks expect prepared input.
        if (version_compare(wp_get_wp_version(), '7.2', '>=')) {
            $input = $ability->prepare_input($input);

            if ($input instanceof WP_Error) {
                // execute() reports the same error to the model.
                return true;
            }
        }

        return $ability->check_permissions($input);
    }

    /**
     * A filter taking from the agent user every capability the person lacks.
     *
     * It asks about the capability as requested, with its object: editing one post
     * does not need the same right for its author as for someone else.
     *
     * @return Closure(array<string, bool>, list<string>, array<int, mixed>, WP_User): array<string, bool>
     */
    private function ceiling(int $agentUser, int $person): Closure
    {
        return static function (array $granted, array $needed, array $request, WP_User $user) use ($agentUser, $person): array {
            if ($user->ID !== $agentUser || user_can($person, (string) $request[0], ...array_slice($request, 2))) {
                return $granted;
            }

            foreach ($needed as $capability) {
                $granted[$capability] = false;
            }

            return $granted;
        };
    }

    /**
     * Turn what the ability gave into what the model reads.
     */
    private function result(ToolCall $call, mixed $result): ToolResult
    {
        if ($result instanceof WP_Error) {
            return ToolResult::failure($call, match ($result->get_error_code()) {
                // Written by core about the arguments: the model can correct them.
                'ability_invalid_input', 'ability_missing_input_schema' => $result->get_error_message(),
                'ability_invalid_permissions' => 'The agent user is not allowed to do this.',
                default => sprintf('The ability failed (%s).', $result->get_error_code()),
            });
        }

        $json = wp_json_encode($result);

        if ($json === false) {
            return ToolResult::failure($call, 'The ability returned something that cannot be read.');
        }

        if (strlen($json) <= $this->maxResultBytes) {
            return ToolResult::success($call, json_decode($json, true));
        }

        return ToolResult::success($call, [
            'truncated' => true,
            'notice' => sprintf('The result was %d bytes long and was cut. Ask for less to see all of it.', strlen($json)),
            'partial' => mb_strcut($json, 0, $this->maxResultBytes, 'UTF-8'),
        ]);
    }
}
