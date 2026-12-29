<?php

declare(strict_types=1);

use Pollora\Adi\AgentBuilder;
use Pollora\Adi\AgentRegistry;
use Pollora\Adi\Application\PurgeRuns;
use Pollora\Adi\Domain\Agent\Trigger;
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

/** Says how it would rename a post, and could put the title back. */
final class ProposeTitle extends WP_Ability
{
    /** @return list<array<string, mixed>> */
    public function preview(mixed $input): array
    {
        $post = get_post($input['id']);

        return [['type' => 'post', 'id' => (string) $post->ID, 'before' => ['title' => $post->post_title], 'after' => ['title' => $input['title']]]];
    }

    public function state(string $type, string $id, array $fields): array
    {
        return ['title' => get_post((int) $id)->post_title];
    }

    public function createdId(mixed $result): ?string
    {
        return null;
    }

    public function restore(string $type, string $id, ?array $before): bool
    {
        return true;
    }
}

it('writes down what a dry run would change, keeps it through a redacted purge, then lets it expire', function (): void {
    global $wpdb;

    // A site installed before dry runs: the column is added by the next install.
    (new RunSchema($wpdb))->install();
    $wpdb->query('ALTER TABLE '.(new RunSchema($wpdb))->runs().' DROP COLUMN dry_run');
    update_option('pollora_adi_runs_version', '4');
    (new RunSchema($wpdb))->install();

    $suffix = bin2hex(random_bytes(6));
    $agent = 'it-'.$suffix;
    $name = 'it/propose-'.$suffix;
    $registry = WP_Abilities_Registry::get_instance();
    $ran = 0;
    $registry->register($name, [
        'label' => 'Rename',
        'description' => 'Rename a post.',
        'category' => 'site',
        'input_schema' => ['type' => 'object', 'properties' => ['id' => ['type' => 'integer'], 'title' => ['type' => 'string']]],
        'permission_callback' => static fn (): bool => current_user_can('edit_posts'),
        'execute_callback' => static function () use (&$ran): array {
            $ran++;

            return [];
        },
        'meta' => ['annotations' => ['readonly' => false, 'destructive' => false]],
        'ability_class' => ProposeTitle::class,
    ]);
    $agents = new AgentRegistry;
    $agents->add((new AgentBuilder($agent))->instructions('Rename.')->uses($name));
    get_userdata((new AgentAccount)->id($agent))->add_cap('edit_posts');
    $post = wp_insert_post(['post_title' => 'Old', 'post_status' => 'draft']);

    $runs = new WpdbRunStore($wpdb);
    $changesets = new WpdbChangesetStore($wpdb);
    $content = new WpdbRunContent($wpdb);
    $run = Run::queue(wp_generate_uuid4(), $agent, Trigger::manual(), IdempotencyKey::for($agent, Trigger::manual(), dryRun: true), new DateTimeImmutable, dryRun: true);
    $runs->add($run);

    try {
        $result = (new AbilityToolGateway($agents, changesets: $changesets))->simulate(new ToolCall('1', $name, ['id' => $post, 'title' => 'New'], position: 1, index: 0), $run);
        $stored = $runs->find($run->id);

        expect($result->failed())->toBeFalse()
            ->and($ran)->toBe(0)
            ->and(get_post($post)->post_title)->toBe('Old')
            ->and($stored->dryRun)->toBeTrue()
            ->and($changesets->of($run->id)[0]->status)->toBe(ChangeStatus::Pending)
            ->and($changesets->of($run->id)[0]->change->after)->toBe(['title' => 'New']);

        $runs->update($runs->update($stored->become(RunStatus::Running, new DateTimeImmutable))->become(RunStatus::Completed, new DateTimeImmutable));
        (new PurgeRuns($content, new Retention(redacted: true), static fn (): DateTimeImmutable => new DateTimeImmutable('+1 minute')))->purge();

        expect($changesets->of($run->id)[0]->status)->toBe(ChangeStatus::Pending)
            ->and($changesets->of($run->id)[0]->arguments)->toBe(['id' => $post, 'title' => 'New']);

        (new PurgeRuns($content, new Retention, static fn (): DateTimeImmutable => new DateTimeImmutable('+8 days')))->purge();
        $discarded = $changesets->of($run->id)[0];

        expect($discarded->status)->toBe(ChangeStatus::Discarded)
            ->and($discarded->arguments)->toBe([])
            ->and($discarded->change->after)->toBeNull()
            ->and($discarded->beforeFingerprint)->toBeNull();
    } finally {
        $registry->unregister($name);
        wp_delete_post($post, true);
    }
});
