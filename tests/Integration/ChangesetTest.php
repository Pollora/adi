<?php

declare(strict_types=1);

use Pollora\Adi\AgentBuilder;
use Pollora\Adi\AgentRegistry;
use Pollora\Adi\Application\PurgeRuns;
use Pollora\Adi\Domain\Agent\Trigger;
use Pollora\Adi\Domain\Change\Change;
use Pollora\Adi\Domain\Change\ChangeStatus;
use Pollora\Adi\Domain\Run\IdempotencyKey;
use Pollora\Adi\Domain\Run\Retention;
use Pollora\Adi\Domain\Run\Run;
use Pollora\Adi\Domain\Run\RunStatus;
use Pollora\Adi\Domain\Tool\ToolCall;
use Pollora\Adi\Infrastructure\WordPress\AbilityToolGateway;
use Pollora\Adi\Infrastructure\WordPress\AgentAccount;
use Pollora\Adi\Infrastructure\WordPress\RunSchema;
use Pollora\Adi\Infrastructure\WordPress\WpdbChangesetStore;
use Pollora\Adi\Infrastructure\WordPress\WpdbRunContent;
use Pollora\Adi\Infrastructure\WordPress\WpdbRunStore;

require_once __DIR__.'/run.php';

/** Says what it would change, and that it cannot put it back. */
final class RenameForGood extends WP_Ability
{
    /** @return list<array<string, mixed>> */
    public function preview(mixed $input): array
    {
        return [['type' => 'post', 'id' => (string) $input['id'], 'before' => ['title' => get_post($input['id'])->post_title], 'after' => ['title' => $input['title']]]];
    }

    /** @return array<string, mixed> */
    public function state(string $type, string $id, array $fields): array
    {
        return ['title' => get_post((int) $id)->post_title];
    }

    public function createdId(mixed $result): ?string
    {
        return null;
    }
}

/** Renames a post, and can say what it would change. */
final class RenamePost extends WP_Ability
{
    /** @return list<array<string, mixed>>|WP_Error */
    public function preview(mixed $input): array|WP_Error
    {
        $post = get_post($input['id']);

        return [[
            'type' => 'post',
            'id' => (string) $post->ID,
            'before' => ['title' => $post->post_title],
            'after' => ['title' => $input['title']],
            'reversible' => ($input['forever'] ?? false) !== true,
        ]];
    }

    /** @return array<string, mixed>|null */
    public function state(string $type, string $id, array $fields): ?array
    {
        $post = get_post((int) $id);

        return $post instanceof WP_Post ? ['title' => $post->post_title] : null;
    }

    public function createdId(mixed $result): ?string
    {
        return null;
    }

    public function restore(string $type, string $id, ?array $before): bool
    {
        return wp_update_post(['ID' => (int) $id, 'post_title' => $before['title'] ?? '']) !== 0;
    }
}

beforeEach(function (): void {
    global $wpdb;

    (new RunSchema($wpdb))->install();

    $suffix = bin2hex(random_bytes(6));
    $this->agent = 'it-'.$suffix;
    $this->ability = 'it/rename-'.$suffix;
    $this->plain = 'it/touch-'.$suffix;
    $this->ran = 0;
    $this->fails = false;

    $args = [
        'label' => 'Rename',
        'description' => 'Rename a post.',
        'category' => 'site',
        'input_schema' => ['type' => 'object', 'properties' => ['id' => ['type' => 'integer'], 'title' => ['type' => 'string'], 'forever' => ['type' => 'boolean']], 'required' => ['id', 'title']],
        'permission_callback' => static fn (array $input): bool => current_user_can('edit_post', $input['id']),
        'execute_callback' => function (array $input): array|WP_Error {
            $this->ran++;
            wp_update_post(['ID' => $input['id'], 'post_title' => $input['title']]);

            return $this->fails ? new WP_Error('half_done', 'Half done.') : ['id' => $input['id']];
        },
        'meta' => ['annotations' => ['readonly' => false, 'destructive' => false]],
    ];
    $registry = WP_Abilities_Registry::get_instance();
    $registry->register($this->ability, $args + ['ability_class' => RenamePost::class]);
    $registry->register($this->plain, $args);

    $this->agents = new AgentRegistry;
    $this->agents->add((new AgentBuilder($this->agent))->instructions('Rename.')->uses($this->ability, $this->plain));
    get_userdata((new AgentAccount)->id($this->agent))->add_cap('edit_posts');
    get_userdata((new AgentAccount)->id($this->agent))->add_cap('edit_others_posts');

    // Saved by WordPress, which may rewrite the title: what is read back is what counts.
    $this->post = (int) wp_insert_post(['post_title' => 'Before', 'post_status' => 'draft']);
    $this->run = integrationRun($this->agent);
    $this->store = new WpdbChangesetStore($wpdb);
    $this->call = fn (array $arguments = [], ?string $ability = null) => (new AbilityToolGateway($this->agents))->execute(
        new ToolCall('call-1', $ability ?? $this->ability, ['id' => $this->post, 'title' => 'After', ...$arguments]),
        $this->run,
    );
});

afterEach(function (): void {
    wp_delete_post($this->post, true);
    WP_Abilities_Registry::get_instance()->unregister($this->ability);
    WP_Abilities_Registry::get_instance()->unregister($this->plain);
});

it('says which writes can be undone', function (): void {
    [$previewed, $plain] = (new AbilityToolGateway($this->agents))->describe([$this->ability, $this->plain]);

    expect($previewed->reversible)->toBeTrue()->and($plain->reversible)->toBeFalse();
});

it('records what a write changed, with the state read back', function (): void {
    $filter = static fn (array $data): array => ['post_title' => $data['post_title'].'!'] + $data;
    add_filter('wp_insert_post_data', $filter);
    $result = ($this->call)();
    remove_filter('wp_insert_post_data', $filter);
    [$recorded] = $this->store->of($this->run->id);

    expect($result->error)->toBeNull()
        ->and($recorded->status)->toBe(ChangeStatus::Applied)
        ->and($recorded->ability)->toBe($this->ability)
        ->and($recorded->arguments)->toBe(['id' => $this->post, 'title' => 'After'])
        ->and($recorded->change->objectId)->toBe((string) $this->post)
        ->and($recorded->change->before)->toBe(['title' => 'Before'])
        ->and($recorded->change->after)->toBe(['title' => 'After!'])
        ->and($recorded->beforeFingerprint)->toBe(Change::fingerprint(['title' => 'Before']));
});

it('records what a failed write still changed', function (): void {
    $this->fails = true;

    expect(($this->call)()->failed())->toBeTrue();
    [$recorded] = $this->store->of($this->run->id);

    expect($recorded->status)->toBe(ChangeStatus::Failed)->and($recorded->change->after)->toBe(['title' => 'After']);
});

it('does not write when the changeset cannot be written down', function (bool $foreseen): void {
    global $wpdb;

    $table = (new RunSchema($wpdb))->changesets();
    $break = static fn (string $query): string => str_starts_with($query, "INSERT INTO `{$table}`") ? 'broken query' : $query;
    add_filter('query', $break);
    $shown = $wpdb->suppress_errors(true);
    $result = ($this->call)(ability: $foreseen ? $this->ability : $this->plain);
    $wpdb->suppress_errors($shown);
    remove_filter('query', $break);

    expect($result->failed())->toBeTrue()
        ->and($this->ran)->toBe(0)
        ->and(get_post($this->post)?->post_title)->toBe('Before');
})->with(['foreseen' => true, 'not foreseen' => false]);

it('writes down a write it cannot foresee, and that it cannot be undone', function (): void {
    ($this->call)(ability: $this->plain);
    [$recorded] = $this->store->of($this->run->id);

    expect($this->ran)->toBe(1)
        ->and($recorded->status)->toBe(ChangeStatus::Applied)
        ->and($recorded->ability)->toBe($this->plain)
        ->and($recorded->change)->toBeNull()
        ->and($recorded->reversible())->toBeFalse();
});

it('writes nothing down for a write refused before it runs', function (Closure $arguments, string $why): void {
    $call = new ToolCall('call-1', $this->plain, $arguments($this->post));
    $result = (new AbilityToolGateway($this->agents))->execute($call, $this->run);

    // A change there would stand for a write that cannot be undone, and hold back the undo of others.
    expect($result->error)->toContain($why)
        ->and($this->ran)->toBe(0)
        ->and($this->store->of($this->run->id))->toBe([]);
})->with([
    'not allowed' => [static fn (): array => ['id' => (int) wp_insert_post(['post_title' => 'Theirs', 'post_status' => 'private', 'post_type' => 'page']), 'title' => 'After'], 'not allowed'],
    'invalid input' => [static fn (int $post): array => ['id' => $post], 'title'],
]);

it('keeps apart two calls the provider gave no identifier, by their place', function (): void {
    $gateway = new AbilityToolGateway($this->agents);

    foreach ([0, 1] as $index) {
        $gateway->execute((new ToolCall('', $this->ability, ['id' => $this->post, 'title' => "Title {$index}"]))->at(1, $index), $this->run);
    }

    expect(array_map(static fn ($one): array => [$one->position, $one->index, $one->rank], $this->store->of($this->run->id)))->toBe([[1, 0, 0], [1, 1, 0]]);
});

it('neither previews nor writes for an agent that lacks the right', function (): void {
    get_userdata((new AgentAccount)->id($this->agent))->remove_cap('edit_others_posts');
    get_userdata((new AgentAccount)->id($this->agent))->remove_cap('edit_posts');

    expect(($this->call)()->error)->toContain('not allowed')
        ->and($this->ran)->toBe(0)
        ->and($this->store->of($this->run->id))->toBe([]);
});

it('does not run a call that cannot be undone and was not announced as destructive', function (): void {
    expect(($this->call)(['forever' => true])->error)->toContain('cannot be undone')
        ->and($this->ran)->toBe(0)
        ->and($this->store->of($this->run->id))->toBe([]);
});

it('erases the content of a changeset after its own retention, and keeps the rest', function (): void {
    global $wpdb;

    $runs = new WpdbRunStore($wpdb);
    $queued = Run::queue(wp_generate_uuid4(), $this->agent, Trigger::manual(), IdempotencyKey::for($this->agent, Trigger::manual(), occurrence: 'purge'), new DateTimeImmutable('-40 days'));
    $runs->add($queued);
    $this->run = $queued;
    ($this->call)();
    $runs->update($queued->become(RunStatus::Cancelled, new DateTimeImmutable('-40 days')));

    (new PurgeRuns(new WpdbRunContent($wpdb)))->purge();

    expect($this->store->of($queued->id)[0]->change->before)->toBe(['title' => 'Before']);

    (new PurgeRuns(new WpdbRunContent($wpdb), new Retention(changesetDays: 30)))->purge();
    [$recorded] = $this->store->of($queued->id);

    expect($recorded->arguments)->toBe([])
        ->and($recorded->change->before)->toBeNull()
        ->and($recorded->change->after)->toBeNull()
        ->and($recorded->change->objectId)->toBe((string) $this->post)
        ->and($recorded->beforeFingerprint)->toBeNull();
});

it('keeps an identifier that is not a number as it is', function (): void {
    $id = $this->store->begin($this->run->id, new ToolCall('call-9', $this->ability, []), 0, new Change('option', 'blogname', ['value' => 'Old'], ['value' => 'New']));

    expect($this->store->of($this->run->id)[0]->change->objectId)->toBe('blogname');

    $this->store->complete($id, ChangeStatus::Applied, 'post_tag:news', ['value' => 'New']);

    expect($this->store->of($this->run->id)[0]->change->objectId)->toBe('post_tag:news');
});

it('takes a write it cannot put back for a final one, and still runs it once approved', function (): void {
    $ability = 'it/forget-'.substr($this->agent, 3);
    $held = wp_get_ability($this->ability);
    WP_Abilities_Registry::get_instance()->register($ability, [
        'label' => 'Forget',
        'description' => 'Renames a post, and cannot put the name back.',
        'category' => 'site',
        'input_schema' => $held->get_input_schema(),
        'permission_callback' => static fn (): bool => true,
        'execute_callback' => static fn (array $input): array => ['id' => wp_update_post(['ID' => $input['id'], 'post_title' => $input['title']])],
        'meta' => ['annotations' => ['readonly' => false, 'destructive' => false]],
        'ability_class' => RenameForGood::class,
    ]);
    $this->agents = new AgentRegistry;
    $this->agents->add((new AgentBuilder($this->agent))->instructions('Rename.')->uses($ability));
    [$described] = (new AbilityToolGateway($this->agents))->describe([$ability]);
    $result = ($this->call)(ability: $ability);
    [$recorded] = $this->store->of($this->run->id);
    WP_Abilities_Registry::get_instance()->unregister($ability);

    expect($described->reversible)->toBeFalse()
        ->and($result->error)->toBeNull()
        ->and($recorded->change->before)->toBe(['title' => 'Before'])
        ->and($recorded->reversible())->toBeFalse();
});
