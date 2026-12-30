<?php

declare(strict_types=1);

use Pollora\Adi\AgentRegistry;
use Pollora\Adi\Application\ChangeSiteSettings;
use Pollora\Adi\Application\EffectiveSettings;
use Pollora\Adi\Domain\Access\Capability;
use Pollora\Adi\Infrastructure\WordPress\AiClientModelGateway;
use Pollora\Adi\Infrastructure\WordPress\RestSiteSettings;
use Pollora\Adi\Infrastructure\WordPress\WpdbSiteSettingsStore;

require_once __DIR__.'/FakeProvider.php';

beforeEach(function (): void {
    global $wpdb, $wp_rest_server;

    delete_option(WpdbSiteSettingsStore::OPTION);
    $this->previous = get_current_user_id();
    $this->store = new WpdbSiteSettingsStore($wpdb);

    $wp_rest_server = null;
    (new RestSiteSettings(
        new AgentRegistry,
        fn (): EffectiveSettings => new EffectiveSettings($this->store),
        fn (): ChangeSiteSettings => new ChangeSiteSettings(new EffectiveSettings($this->store), $this->store),
        static fn (): array => [],
    ))->register();
    rest_get_server();

    $user = wp_insert_user(['user_login' => 'settings-'.bin2hex(random_bytes(6)), 'user_pass' => wp_generate_password(), 'role' => 'subscriber']);
    get_userdata($user)->add_cap(Capability::ManageAgents->value);
    wp_set_current_user($user);

    $this->call = static function (string $method, array $body = []): WP_REST_Response {
        $request = new WP_REST_Request($method, '/adi/v1/settings');

        if ($method === 'POST') {
            $request->set_header('content-type', 'application/json');
            $request->set_body((string) wp_json_encode($body));
        }

        return rest_do_request($request);
    };
});

afterEach(function (): void {
    global $wp_rest_server;

    delete_option(WpdbSiteSettingsStore::OPTION);
    remove_all_actions('rest_api_init');
    add_action('rest_api_init', 'register_initial_settings', 10);
    add_action('rest_api_init', 'create_initial_rest_routes', 99);
    $wp_rest_server = null;
    wp_set_current_user($this->previous);
});

it('saves tiers, providers and retention, an empty list of providers staying none', function (): void {
    $response = ($this->call)('POST', [
        'tiers' => ['standard' => ['anthropic/one', 'openai/two']],
        'providers' => ['personal' => [], 'internal' => ['anthropic']],
        'retention' => ['days' => 5, 'redacted' => false, 'changeset_days' => 10, 'pending_days' => 2],
    ]);
    $data = $response->get_data();

    expect($response->get_status())->toBe(200)
        ->and($data['tiers']['standard'])->toBe(['models' => ['anthropic/one', 'openai/two'], 'source' => 'admin'])
        ->and($data['sensitivities']['personal'])->toBe(['providers' => [], 'source' => 'admin'])
        ->and($data['sensitivities']['public'])->toBe(['providers' => null, 'source' => 'none'])
        ->and($data['retention']['days'])->toBe(5);

    $data = ($this->call)('POST', ['providers' => ['internal' => null], 'retention' => null])->get_data();

    expect($data['sensitivities']['internal']['providers'])->toBeNull()
        ->and($data['retention']['source'])->toBe('none')
        ->and($data['tiers']['standard']['source'])->toBe('admin');
});

it('says the saved settings cannot be read, and replaces them only when told to', function (): void {
    add_option(WpdbSiteSettingsStore::OPTION, '{broken', '', false);

    expect(($this->call)('GET')->get_data()['unreadable'])->toBeTrue()
        ->and(($this->call)('POST', ['tiers' => ['small' => ['a/b']]])->get_status())->toBe(400)
        ->and(($this->call)('POST', ['tiers' => ['small' => ['a/b']], 'start_over' => true])->get_data()['unreadable'])->toBeFalse();
});

it('is not for a visitor', function (): void {
    wp_set_current_user(0);

    expect(($this->call)('GET')->get_status())->toBe(401);
});

it('lists the models of a provider that can call tools', function (): void {
    FakeProvider::install();
    add_filter('pre_http_request', $http = static fn (): array => [
        'headers' => [], 'response' => ['code' => 200, 'message' => 'OK'], 'cookies' => [], 'filename' => null,
        'body' => (string) wp_json_encode(['data' => [['id' => 'fake-1']]]),
    ]);

    try {
        $listed = array_column((new AiClientModelGateway)->providers(), null, 'id');

        expect($listed[FakeProvider::ID])->toBe(['id' => FakeProvider::ID, 'name' => 'adi fake', 'models' => [['id' => 'fake-1', 'name' => 'Fake 1']]]);
    } finally {
        remove_filter('pre_http_request', $http);
    }
});
