<?php

declare(strict_types=1);

use Pollora\Adi\AgentBuilder;
use Pollora\Adi\AgentRegistry;
use Pollora\Adi\Domain\Tool\ToolCall;
use Pollora\Adi\Infrastructure\WordPress\AbilityToolGateway;
use Pollora\Adi\Infrastructure\WordPress\AgentAccount;
use Pollora\Adi\Infrastructure\WordPress\RunSchema;

require_once __DIR__.'/run.php';

/** Says it changes the text of a post. */
final class ReplaceContent extends WP_Ability
{
    /** @return list<array<string, mixed>> */
    public function preview(mixed $input): array
    {
        return [['type' => 'post', 'id' => (string) $input['id'], 'before' => ['post_content' => get_post($input['id'])->post_content], 'after' => ['post_content' => 'Rewritten']]];
    }

    public function state(string $type, string $id, array $fields): array
    {
        return ['post_content' => get_post((int) $id)->post_content];
    }

    public function createdId(mixed $result): ?string
    {
        return null;
    }
}

it('keeps a revision of what a post held before the first write to it', function (): void {
    global $wpdb;

    (new RunSchema($wpdb))->install();
    $suffix = bin2hex(random_bytes(6));
    $agent = 'it-'.$suffix;
    $name = 'it/replace-'.$suffix;
    $registry = WP_Abilities_Registry::get_instance();
    $registry->register($name, [
        'label' => 'Replace',
        'description' => 'Replace the text.',
        'category' => 'site',
        'input_schema' => ['type' => 'object', 'properties' => ['id' => ['type' => 'integer']]],
        'permission_callback' => static fn (): bool => current_user_can('edit_posts'),
        'execute_callback' => static fn (array $input): array => ['id' => wp_update_post(['ID' => $input['id'], 'post_content' => 'Rewritten'])],
        'meta' => ['annotations' => ['readonly' => false, 'destructive' => false]],
        'ability_class' => ReplaceContent::class,
    ]);
    $agents = new AgentRegistry;
    $agents->add((new AgentBuilder($agent))->instructions('Write.')->uses($name));
    get_userdata((new AgentAccount)->id($agent))->add_cap('edit_posts');
    $post = wp_insert_post(['post_title' => 'T', 'post_content' => 'Original', 'post_status' => 'draft']);

    try {
        $result = (new AbilityToolGateway($agents))->execute(new ToolCall('1', $name, ['id' => $post]), integrationRun($agent));
        $kept = array_map(static fn (WP_Post $revision): string => $revision->post_content, array_values(wp_get_post_revisions($post)));

        expect($result->error)->toBeNull()
            ->and($kept)->toContain('Original');
    } finally {
        $registry->unregister($name);
        wp_delete_post($post, true);
    }
});
