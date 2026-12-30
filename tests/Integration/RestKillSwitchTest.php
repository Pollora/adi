<?php

declare(strict_types=1);

use Pollora\Adi\AgentBuilder;
use Pollora\Adi\AgentRegistry;
use Pollora\Adi\Application\StopAgents;
use Pollora\Adi\Domain\Access\Capability;
use Pollora\Adi\Domain\Agent\Trigger;
use Pollora\Adi\Domain\Run\IdempotencyKey;
use Pollora\Adi\Domain\Run\Run;
use Pollora\Adi\Domain\Run\RunStatus;
use Pollora\Adi\Infrastructure\WordPress\Capabilities;
use Pollora\Adi\Infrastructure\WordPress\RestKillSwitch;
use Pollora\Adi\Infrastructure\WordPress\RunSchema;
use Pollora\Adi\Infrastructure\WordPress\WpdbKillSwitch;
use Pollora\Adi\Infrastructure\WordPress\WpdbRunJournal;
use Pollora\Adi\Infrastructure\WordPress\WpdbRunStore;

beforeEach(function (): void {
    global $wpdb, $wp_rest_server;

    (new RunSchema($wpdb))->install();
    (new Capabilities)->install();
    $this->previous = get_current_user_id();
    $suffix = bin2hex(random_bytes(6));
    $this->agent = 'it-'.$suffix;

    $agents = new AgentRegistry;
    $agents->add((new AgentBuilder($this->agent))->instructions('Write.')->uses('it/write'));
    $this->runs = new WpdbRunStore($wpdb);
    $this->switch = new WpdbKillSwitch($wpdb);
    $this->switch->resume();

    $wp_rest_server = null;
    (new RestKillSwitch(
        $agents,
        fn (): StopAgents => new StopAgents($agents, $this->runs, new WpdbRunJournal($wpdb), $this->switch),
        fn (): WpdbKillSwitch => $this->switch,
    ))->register();
    rest_get_server();

    $this->as = function (string ...$capabilities) use ($suffix): void {
        $user = wp_insert_user(['user_login' => 'stop-'.$suffix.'-'.bin2hex(random_bytes(4)), 'user_pass' => wp_generate_password(), 'role' => 'subscriber']);

        foreach ($capabilities as $capability) {
            get_userdata($user)->add_cap($capability);
        }

        wp_set_current_user($user);
    };
    $this->call = static function (array $body): WP_REST_Response {
        $request = new WP_REST_Request('POST', '/adi/v1/kill-switch');
        $request->set_header('content-type', 'application/json');
        $request->set_body((string) wp_json_encode($body));

        return rest_do_request($request);
    };
    $this->queue = function (): Run {
        $run = Run::queue(wp_generate_uuid4(), $this->agent, Trigger::manual(), IdempotencyKey::for($this->agent, Trigger::manual(), occurrence: wp_generate_uuid4()), new DateTimeImmutable, [], 1);
        $this->runs->add($run);

        return $run;
    };
});

afterEach(function (): void {
    global $wp_rest_server;

    $this->switch->resume();
    $this->switch->resume($this->agent);
    remove_all_actions('rest_api_init');
    add_action('rest_api_init', 'register_initial_settings', 10);
    add_action('rest_api_init', 'create_initial_rest_routes', 99);
    $wp_rest_server = null;
    wp_set_current_user($this->previous);
});

it('takes adi_kill_switch, which managing agents does not give', function (): void {
    ($this->as)(Capability::View->value, Capability::ManageAgents->value);

    expect(($this->call)(['action' => 'stop'])->get_status())->toBe(403)
        ->and($this->switch->stopsAll())->toBeFalse();
});

it('cancels what waits, and keeps an agent stopped by name when all resume', function (): void {
    $run = ($this->queue)();
    ($this->as)(Capability::KillSwitch->value);

    expect(($this->call)(['action' => 'stop', 'agent' => $this->agent])->get_data())->toBe(['cancelled' => 1, 'complete' => true])
        ->and($this->runs->find($run->id)?->status)->toBe(RunStatus::Cancelled);

    ($this->call)(['action' => 'stop']);
    ($this->call)(['action' => 'resume']);

    expect($this->switch->stopsAll())->toBeFalse()
        ->and($this->switch->stops($this->agent))->toBeTrue();

    ($this->call)(['action' => 'resume', 'agent' => $this->agent]);

    expect($this->switch->stops($this->agent))->toBeFalse();
});

it('does not take a mistyped agent for a stopped one', function (): void {
    ($this->as)(Capability::KillSwitch->value);

    expect(($this->call)(['action' => 'stop', 'agent' => 'nobody'])->get_status())->toBe(404)
        ->and($this->switch->stops('nobody'))->toBeFalse();
});
