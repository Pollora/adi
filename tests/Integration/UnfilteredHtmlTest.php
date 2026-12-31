<?php

declare(strict_types=1);

use Pollora\Adi\AgentBuilder;
use Pollora\Adi\AgentRegistry;
use Pollora\Adi\Domain\Tool\ToolCall;
use Pollora\Adi\Infrastructure\WordPress\AbilityToolGateway;
use Pollora\Adi\Infrastructure\WordPress\AgentAccount;
use Pollora\Adi\Infrastructure\WordPress\RunSchema;

require_once __DIR__.'/run.php';

/** Retitles a post, and can say what it would change. */
final class Retitle extends WP_Ability
{
    /** @return list<array<string, mixed>> */
    public function preview(mixed $input): array
    {
        return [['type' => 'post', 'id' => (string) $input['id'], 'before' => ['post_title' => get_post($input['id'])->post_title], 'after' => ['post_title' => $input['title']]]];
    }

    /** @return array<string, mixed> */
    public function state(string $type, string $id, array $fields): array
    {
        return ['post_title' => get_post((int) $id)->post_title];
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

beforeEach(function (): void {
    global $wpdb;

    (new RunSchema($wpdb))->install();

    $suffix = bin2hex(random_bytes(6));
    $this->agent = 'it-'.$suffix;
    $this->ability = 'it/retitle-'.$suffix;

    WP_Abilities_Registry::get_instance()->register($this->ability, [
        'label' => 'Retitle',
        'description' => 'Retitle a post.',
        'category' => 'site',
        'ability_class' => Retitle::class,
        'input_schema' => ['type' => 'object', 'properties' => ['id' => ['type' => 'integer'], 'title' => ['type' => 'string']], 'required' => ['id', 'title']],
        'permission_callback' => static fn (array $input): bool => current_user_can('edit_post', $input['id']),
        'execute_callback' => static function (array $input): array {
            wp_update_post(['ID' => $input['id'], 'post_title' => $input['title']]);

            return ['id' => $input['id']];
        },
        'meta' => ['annotations' => ['readonly' => false, 'destructive' => false]],
    ]);

    $this->agents = new AgentRegistry;
    $this->agents->add((new AgentBuilder($this->agent))->instructions('Retitle.')->uses($this->ability));
    $user = get_userdata((new AgentAccount)->id($this->agent));
    $user->add_cap('edit_posts');
    $user->add_cap('edit_others_posts');

    // Written as someone who may post any HTML.
    $this->write = function (string $content): int {
        kses_remove_filters();
        $post = (int) wp_insert_post(wp_slash(['post_title' => 'Before', 'post_status' => 'draft', 'post_content' => $content]));
        kses_init();

        return $post;
    };
    $this->retitle = fn (int $post) => (new AbilityToolGateway($this->agents))->execute(
        new ToolCall('call-1', $this->ability, ['id' => $post, 'title' => 'After']),
        integrationRun($this->agent),
    );
});

afterEach(function (): void {
    WP_Abilities_Registry::get_instance()->unregister($this->ability);
});

it('refuses a write that would strip content it does not touch', function (): void {
    $content = '<p>Watch.</p><iframe src="https://example.test/video"></iframe>';
    $post = ($this->write)($content);

    $result = ($this->retitle)($post);

    expect($result->error)->toContain('unfiltered HTML')
        ->and(get_post($post)->post_title)->toBe('Before')
        ->and(get_post($post)->post_content)->toBe($content);

    wp_delete_post($post, true);
});

it('writes where filtering keeps what was there', function (): void {
    $post = ($this->write)('<p>Salt & pepper,<br> "quoted".</p><!-- wp:paragraph --><p>Block</p><!-- /wp:paragraph -->');

    expect(($this->retitle)($post)->error)->toBeNull()
        ->and(get_post($post)->post_title)->toBe('After');

    wp_delete_post($post, true);
});
