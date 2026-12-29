<?php

declare(strict_types=1);

use Pollora\Adi\AgentBuilder;
use Pollora\Adi\AgentRegistry;
use Pollora\Adi\Domain\Tool\ToolCall;
use Pollora\Adi\Infrastructure\WordPress\AbilityToolGateway;
use Pollora\Adi\Infrastructure\WordPress\AgentAccount;

require_once __DIR__.'/run.php';

/** Creates a post, and can say what it would create. */
final class CreatePost extends WP_Ability
{
    /** @return list<array<string, mixed>> */
    public function preview(mixed $input): array
    {
        return [['type' => 'post', 'id' => null, 'before' => null, 'after' => ['post_status' => $input['status'] ?? 'publish']]];
    }

    public function state(string $type, string $id, array $fields): ?array
    {
        return null;
    }

    public function createdId(mixed $result): ?string
    {
        return null;
    }
}

it('tells from the preview that a call publishes, whatever its arguments say, without writing anything', function (): void {
    $suffix = bin2hex(random_bytes(6));
    $agent = 'it-'.$suffix;
    $name = 'it/create-'.$suffix;
    $registry = WP_Abilities_Registry::get_instance();
    $ran = 0;
    $registry->register($name, [
        'label' => 'Create',
        'description' => 'Create a post.',
        'category' => 'site',
        'input_schema' => ['type' => 'object', 'properties' => ['status' => ['type' => 'string']], 'default' => []],
        'permission_callback' => static fn (): bool => current_user_can('publish_posts'),
        'execute_callback' => static function () use (&$ran): array {
            $ran++;

            return [];
        },
        'meta' => ['annotations' => ['readonly' => false, 'destructive' => false]],
        'ability_class' => CreatePost::class,
    ]);
    $agents = new AgentRegistry;
    $agents->add((new AgentBuilder($agent))->instructions('Create.')->uses($name));
    get_userdata((new AgentAccount)->id($agent))->add_cap('publish_posts');
    $gateway = new AbilityToolGateway($agents);
    $run = integrationRun($agent);
    $before = get_current_user_id();

    try {
        expect($gateway->publishes(new ToolCall('1', $name, []), $run))->toBeTrue()
            ->and($gateway->publishes(new ToolCall('2', $name, ['status' => 'publish']), $run))->toBeTrue()
            ->and($gateway->publishes(new ToolCall('3', $name, ['status' => 'draft']), $run))->toBeFalse()
            ->and($ran)->toBe(0)
            ->and(get_current_user_id())->toBe($before);
    } finally {
        $registry->unregister($name);
    }
});
