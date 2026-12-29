<?php

declare(strict_types=1);

use Pollora\Adi\AgentBuilder;
use Pollora\Adi\AgentRegistry;
use Pollora\Adi\Application\ApplyChangeset;
use Pollora\Adi\Domain\Agent\Trigger;
use Pollora\Adi\Domain\Change\ChangeStatus;
use Pollora\Adi\Domain\Exception\ChangesetException;
use Pollora\Adi\Domain\Run\IdempotencyKey;
use Pollora\Adi\Domain\Run\Run;
use Pollora\Adi\Domain\Run\RunStatus;
use Pollora\Adi\Domain\Tool\ToolCall;
use Pollora\Adi\Infrastructure\WordPress\AbilityToolGateway;
use Pollora\Adi\Infrastructure\WordPress\AgentAccount;
use Pollora\Adi\Infrastructure\WordPress\Capabilities;
use Pollora\Adi\Infrastructure\WordPress\RunSchema;
use Pollora\Adi\Infrastructure\WordPress\WpdbChangesetStore;
use Pollora\Adi\Infrastructure\WordPress\WpdbKillSwitch;
use Pollora\Adi\Infrastructure\WordPress\WpdbRunJournal;
use Pollora\Adi\Infrastructure\WordPress\WpdbRunStore;

require_once __DIR__.'/run.php';

/** Writes one field of a post, and can say and undo it. */
final class WritePostField extends WP_Ability
{
    /** @return list<array<string, mixed>> */
    public function preview(mixed $input): array
    {
        return [['type' => 'post', 'id' => (string) $input['id'], 'before' => $this->state('post', (string) $input['id'], [$input['field']]), 'after' => [$input['field'] => $input['value']]]];
    }

    /** @return array<string, mixed> */
    public function state(string $type, string $id, array $fields): array
    {
        clean_post_cache((int) $id);
        $post = get_post((int) $id);

        return array_combine($fields, array_map(static fn (string $field): string => $post->{$field}, $fields));
    }

    public function createdId(mixed $result): ?string
    {
        return null;
    }

    public function restore(string $type, string $id, ?array $before): bool
    {
        return wp_update_post(['ID' => (int) $id] + $before) !== 0;
    }
}

/**
 * A completed dry run that proposes these writes on one post, ready to be applied.
 *
 * @param  list<array{string, string}>  $writes  Field and value.
 * @param  bool  $asked  Whether an editor asked for the run, whose rights then bound it.
 * @return object{post: int, run: Run, agent: string, user: int, apply: Closure, statuses: Closure}
 */
function proposedRun(array $writes, bool $asked = false): object
{
    global $wpdb;

    (new RunSchema($wpdb))->install();
    (new Capabilities)->install();
    $suffix = bin2hex(random_bytes(6));
    $agent = 'it-'.$suffix;
    $name = 'it/field-'.$suffix;
    WP_Abilities_Registry::get_instance()->register($name, [
        'label' => 'Write',
        'description' => 'Write a field.',
        'category' => 'site',
        'input_schema' => ['type' => 'object', 'properties' => ['id' => ['type' => 'integer'], 'field' => ['type' => 'string'], 'value' => ['type' => 'string']]],
        'permission_callback' => static fn (): bool => current_user_can('edit_posts'),
        'execute_callback' => static fn (array $input): array => ['id' => wp_update_post(['ID' => $input['id'], $input['field'] => $input['value']])],
        'meta' => ['annotations' => ['readonly' => false, 'destructive' => false]],
        'ability_class' => WritePostField::class,
    ]);
    $agents = new AgentRegistry;
    $agents->add((new AgentBuilder($agent))->instructions('Write.')->uses($name));
    $user = (new AgentAccount)->id($agent);
    get_userdata($user)->add_cap('edit_posts');
    get_userdata($user)->add_cap('edit_others_posts');
    $post = wp_insert_post(['post_title' => 'Old', 'post_excerpt' => 'Before', 'post_status' => 'draft']);

    $runs = new WpdbRunStore($wpdb);
    $changesets = new WpdbChangesetStore($wpdb);
    $gateway = new AbilityToolGateway($agents, changesets: $changesets);
    $initiator = $asked ? wp_insert_user(['user_login' => 'asker-'.$suffix, 'user_pass' => wp_generate_password(), 'role' => 'editor']) : null;
    $run = Run::queue(wp_generate_uuid4(), $agent, Trigger::manual(), IdempotencyKey::for($agent, Trigger::manual()), new DateTimeImmutable, initiatedBy: $initiator, dryRun: true);
    $runs->add($run);

    foreach ($writes as $index => [$field, $value]) {
        expect($gateway->simulate(new ToolCall((string) $index, $name, ['id' => $post, 'field' => $field, 'value' => $value], position: 1, index: $index), $run)->error)->toBeNull();
    }

    $runs->update($runs->update($run->become(RunStatus::Running, new DateTimeImmutable))->become(RunStatus::Completed, new DateTimeImmutable));
    $person = wp_insert_user(['user_login' => 'editor-'.$suffix, 'user_pass' => wp_generate_password(), 'role' => 'editor']);
    $apply = new ApplyChangeset($agents, $runs, new WpdbRunJournal($wpdb), $changesets, $gateway, new AgentAccount, new WpdbKillSwitch($wpdb));

    return (object) [
        'post' => $post,
        'run' => $run,
        'user' => $user,
        'initiator' => $initiator,
        'apply' => static fn () => $apply->apply($run->id, $person),
        'statuses' => static fn (): array => array_map(static fn ($change): ChangeStatus => $change->status, $changesets->of($run->id)),
    ];
}

it('applies what a dry run proposed on two fields of a post, once', function (): void {
    $proposed = proposedRun([['post_title', 'New "title" \\ é'], ['post_excerpt', 'After']]);

    try {
        expect(get_post($proposed->post)->post_title)->toBe('Old');

        $application = ($proposed->apply)();

        clean_post_cache($proposed->post);
        expect($application->error)->toBeNull()
            ->and($application->applied)->toBe(2)
            ->and(get_post($proposed->post)->post_excerpt)->toBe('After')
            ->and(($proposed->statuses)())->toBe([ChangeStatus::Applied, ChangeStatus::Applied])
            ->and($proposed->apply)->toThrow(ChangesetException::class, 'nothing left');
    } finally {
        wp_delete_post($proposed->post, true);
    }
});

it('writes nothing at all when the post changed since the simulation', function (): void {
    $proposed = proposedRun([['post_title', 'New'], ['post_excerpt', 'After']]);

    try {
        // Only the second change conflicts: the first must not be made either.
        wp_update_post(['ID' => $proposed->post, 'post_excerpt' => 'Edited by someone']);

        expect($proposed->apply)->toThrow(ChangesetException::class, 'changed since the simulation');
        clean_post_cache($proposed->post);
        expect(get_post($proposed->post)->post_title)->toBe('Old')
            ->and(get_post($proposed->post)->post_excerpt)->toBe('Edited by someone')
            ->and(($proposed->statuses)())->toBe([ChangeStatus::Pending, ChangeStatus::Pending]);
    } finally {
        wp_delete_post($proposed->post, true);
    }
});

it('writes nothing once the agent user lost the right', function (): void {
    $proposed = proposedRun([['post_title', 'New']]);

    try {
        get_userdata($proposed->user)->remove_cap('edit_posts');

        expect($proposed->apply)->toThrow(ChangesetException::class, 'not allowed');
        clean_post_cache($proposed->post);
        expect(get_post($proposed->post)->post_title)->toBe('Old');
    } finally {
        wp_delete_post($proposed->post, true);
    }
});

it('writes nothing once who asked for the run lost the right', function (): void {
    $proposed = proposedRun([['post_title', 'New']], asked: true);

    try {
        get_userdata($proposed->initiator)->set_role('subscriber');

        expect($proposed->apply)->toThrow(ChangesetException::class, 'asked for this run');
        clean_post_cache($proposed->post);
        expect(get_post($proposed->post)->post_title)->toBe('Old');
    } finally {
        wp_delete_post($proposed->post, true);
    }
});

it('lets one of two takes have a pending change', function (): void {
    global $wpdb;

    $proposed = proposedRun([['post_title', 'New']]);

    try {
        $store = new WpdbChangesetStore($wpdb);
        $ids = array_map(static fn ($change): int => $change->id, $store->of($proposed->run->id));

        expect($store->claim($ids))->toBeTrue()
            ->and($store->claim($ids))->toBeFalse()
            ->and(($proposed->statuses)())->toBe([ChangeStatus::Applying])
            ->and($proposed->apply)->toThrow(ChangesetException::class, 'being applied');
    } finally {
        wp_delete_post($proposed->post, true);
    }
});
