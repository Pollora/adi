<?php

declare(strict_types=1);

use Pollora\Adi\AgentRegistry;
use Pollora\Adi\Application\AuthorAgents;
use Pollora\Adi\Application\StopAgents;
use Pollora\Adi\Domain\Access\Capability;
use Pollora\Adi\Domain\Agent\Trigger;
use Pollora\Adi\Domain\Run\IdempotencyKey;
use Pollora\Adi\Domain\Run\Run;
use Pollora\Adi\Domain\Run\RunStatus;
use Pollora\Adi\Domain\Tool\ToolCall;
use Pollora\Adi\Infrastructure\WordPress\AbilityToolGateway;
use Pollora\Adi\Infrastructure\WordPress\AgentAccount;
use Pollora\Adi\Infrastructure\WordPress\AgentSchema;
use Pollora\Adi\Infrastructure\WordPress\RestAuthoring;
use Pollora\Adi\Infrastructure\WordPress\RunSchema;
use Pollora\Adi\Infrastructure\WordPress\WpAbilityCatalog;
use Pollora\Adi\Infrastructure\WordPress\WpAgentRights;
use Pollora\Adi\Infrastructure\WordPress\WpdbAuthoredAgentStore;
use Pollora\Adi\Infrastructure\WordPress\WpdbKillSwitch;
use Pollora\Adi\Infrastructure\WordPress\WpdbRunJournal;
use Pollora\Adi\Infrastructure\WordPress\WpdbRunStore;
use Pollora\Adi\Infrastructure\WordPress\WpdbSettingsStore;

beforeEach(function (): void {
    global $wpdb, $wp_rest_server;

    (new RunSchema($wpdb))->install();
    (new AgentSchema($wpdb))->install();
    $this->previous = get_current_user_id();
    $this->suffix = bin2hex(random_bytes(4));
    $this->offered = 'it/offered-'.$this->suffix;
    $this->hidden = 'it/hidden-'.$this->suffix;
    $this->locked = false;

    $category = static function (): void {
        if (! wp_has_ability_category('it-authoring')) {
            wp_register_ability_category('it-authoring', ['label' => 'Test', 'description' => 'Test.']);
        }
    };
    $register = function (): void {
        foreach ([$this->offered => true, $this->hidden => false] as $name => $offered) {
            wp_register_ability($name, [
                'label' => 'Test', 'description' => 'Reads.', 'category' => 'it-authoring',
                'execute_callback' => static fn (): array => ['ok' => true],
                'permission_callback' => static fn (): bool => current_user_can('edit_posts'),
                'output_schema' => ['type' => 'object'],
                'meta' => ['available_to_admin' => $offered, 'agent_capabilities' => ['edit_posts'], 'annotations' => ['readonly' => true]],
            ]);
        }
    };
    wp_get_abilities();
    add_action('wp_abilities_api_categories_init', $category);
    add_action('wp_abilities_api_init', $register);
    do_action('wp_abilities_api_categories_init', WP_Ability_Categories_Registry::get_instance());
    do_action('wp_abilities_api_init', WP_Abilities_Registry::get_instance());
    remove_action('wp_abilities_api_categories_init', $category);
    remove_action('wp_abilities_api_init', $register);

    $this->agents = new AgentRegistry;
    $this->store = new WpdbAuthoredAgentStore($wpdb);
    $this->agents->useAuthored($this->store);
    $this->agents->useSettings(new WpdbSettingsStore($wpdb));
    $this->runs = new WpdbRunStore($wpdb);

    $wp_rest_server = null;
    (new RestAuthoring(
        $this->agents,
        fn (): AuthorAgents => new AuthorAgents(
            $this->agents,
            $this->store,
            new WpAbilityCatalog,
            new WpAgentRights,
            new WpdbSettingsStore($wpdb),
            new StopAgents($this->agents, $this->runs, new WpdbRunJournal($wpdb), new WpdbKillSwitch($wpdb)),
            ! $this->locked,
            remove_accents(...),
        ),
        fn (): WpdbAuthoredAgentStore => $this->store,
        static fn (): WpAbilityCatalog => new WpAbilityCatalog,
    ))->register();
    rest_get_server();

    $this->as = function (string $role, string ...$capabilities): int {
        $user = wp_insert_user(['user_login' => 'author-'.bin2hex(random_bytes(5)), 'user_pass' => wp_generate_password(), 'role' => $role]);

        foreach ($capabilities as $capability) {
            get_userdata($user)->add_cap($capability);
        }

        wp_set_current_user($user);

        return $user;
    };
    $this->call = static function (string $method, string $path, ?array $body = null): WP_REST_Response {
        $request = new WP_REST_Request($method, '/adi/v1/authoring'.$path);

        if ($body !== null) {
            $request->set_header('content-type', 'application/json');
            $request->set_body((string) wp_json_encode($body));
        }

        return rest_do_request($request);
    };
    $this->draft = fn (array $changes = []): array => $changes + [
        'label' => 'Résumé writer '.$this->suffix,
        'instructions' => 'Write a summary.',
        'abilities' => [$this->offered],
        'tier' => 'standard',
        'sensitivity' => 'internal',
        'per_month_micros' => 5_000_000,
    ];
    $this->caps = static fn (string $id): array => get_userdata((new AgentAccount)->id($id))->allcaps;
});

afterEach(function (): void {
    global $wp_rest_server, $wpdb;

    wp_unregister_ability($this->offered);
    wp_unregister_ability($this->hidden);
    $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE id LIKE %s', (new AgentSchema($wpdb))->table(), '%'.$this->suffix.'%'));
    remove_all_actions('rest_api_init');
    add_action('rest_api_init', 'register_initial_settings', 10);
    add_action('rest_api_init', 'create_initial_rest_routes', 99);
    $wp_rest_server = null;
    wp_set_current_user($this->previous);
});

it('creates an agent with the rights its abilities ask for, and takes them back with it', function (): void {
    ($this->as)('editor', Capability::ManageAgents->value, Capability::ManageBudgets->value);
    $id = ($this->call)('POST', '/agents', ($this->draft)())->get_data()['id'];

    expect($id)->toBe('resume-writer-'.$this->suffix)
        ->and(($this->caps)($id))->toHaveKey('edit_posts')
        ->and(($this->call)('GET', '/agents/'.$id)->get_data()['php'])->toContain("Adi::agent('".$id."')");

    $run = Run::queue(wp_generate_uuid4(), $id, Trigger::manual(), IdempotencyKey::for($id, Trigger::manual(), occurrence: wp_generate_uuid4()), new DateTimeImmutable, [], 1);
    $this->runs->add($run);

    expect(($this->call)('DELETE', '/agents/'.$id)->get_status())->toBe(200)
        ->and($this->agents->has($id))->toBeFalse()
        ->and($this->runs->find($run->id)?->status)->toBe(RunStatus::Cancelled)
        ->and(($this->caps)($id))->not->toHaveKey('edit_posts');

    // The same name again is another agent.
    expect(($this->call)('POST', '/agents', ($this->draft)())->get_data()['id'])->toBe($id.'-2');
});

it('refuses an agent holding more than who saves it', function (): void {
    ($this->as)('subscriber', Capability::ManageAgents->value);

    $response = ($this->call)('POST', '/agents', ($this->draft)());

    expect($response->get_status())->toBe(400)
        ->and($response->get_data()['message'])->toContain('edit_posts')
        ->and($this->agents->has('resume-writer-'.$this->suffix))->toBeFalse();
});

it('creates an agent unable to spend for who may not set budgets', function (): void {
    ($this->as)('editor', Capability::ManageAgents->value);
    $id = ($this->call)('POST', '/agents', ($this->draft)(['per_month_micros' => 9_000_000]))->get_data()['id'];

    expect($this->agents->get($id)->budget->perMonth?->micros)->toBe(0);
});

it('offers only what a developer offered, and stops an ability no longer offered', function (): void {
    ($this->as)('editor', Capability::ManageAgents->value, Capability::ManageBudgets->value);

    expect(array_column(($this->call)('GET', '')->get_data()['abilities'], 'name'))->toContain($this->offered)->not->toContain($this->hidden)
        ->and(($this->call)('POST', '/agents', ($this->draft)(['abilities' => [$this->hidden]]))->get_status())->toBe(400);

    $id = ($this->call)('POST', '/agents', ($this->draft)())->get_data()['id'];
    $run = Run::queue(wp_generate_uuid4(), $id, Trigger::manual(), IdempotencyKey::for($id, Trigger::manual(), occurrence: wp_generate_uuid4()), new DateTimeImmutable);
    $gateway = new AbilityToolGateway($this->agents);
    $call = new ToolCall('1', $this->offered, []);

    expect($gateway->execute($call, $run)->error)->toBeNull();

    $ability = wp_get_ability($this->offered);
    $meta = new ReflectionProperty($ability, 'meta');
    $meta->setValue($ability, ['available_to_admin' => false] + $ability->get_meta());

    expect($gateway->execute($call, $run)->error)->toBe('This agent may not use this ability.');
});

it('refuses to create or change while locked, and keeps the agents that exist', function (): void {
    ($this->as)('editor', Capability::ManageAgents->value, Capability::ManageBudgets->value);
    $id = ($this->call)('POST', '/agents', ($this->draft)())->get_data()['id'];
    $this->locked = true;

    expect(($this->call)('GET', '')->get_data()['allowed'])->toBeFalse()
        ->and(($this->call)('POST', '/agents', ($this->draft)())->get_status())->toBe(400)
        ->and(($this->call)('POST', '/agents/'.$id, ($this->draft)(['label' => 'Other']))->get_status())->toBe(400)
        ->and($this->agents->get($id)->label)->toBe('Résumé writer '.$this->suffix);
});

it('deletes an agent whose row cannot be read', function (): void {
    global $wpdb;

    ($this->as)('editor', Capability::ManageAgents->value, Capability::ManageBudgets->value);
    $id = ($this->call)('POST', '/agents', ($this->draft)())->get_data()['id'];
    $wpdb->update((new AgentSchema($wpdb))->table(), ['definition' => 'not json'], ['id' => $id]);
    $this->agents->forgetAuthored();

    expect($this->agents->isAuthored($id))->toBeTrue()
        ->and(($this->call)('DELETE', '/agents/'.$id)->get_status())->toBe(200)
        ->and($this->agents->has($id))->toBeFalse()
        ->and(($this->caps)($id))->not->toHaveKey('edit_posts');
});

it('is for those who manage agents', function (): void {
    ($this->as)('editor');

    expect(($this->call)('GET', '')->get_status())->toBe(403);
});
