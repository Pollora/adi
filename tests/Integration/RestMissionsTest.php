<?php

declare(strict_types=1);

use Pollora\Adi\Application\UndoMission;
use Pollora\Adi\Domain\Access\Capability;
use Pollora\Adi\Domain\Run\RunEvent;
use Pollora\Adi\Domain\Run\RunEventType;
use Pollora\Adi\Infrastructure\WordPress\AgentAccount;
use Pollora\Adi\Infrastructure\WordPress\Capabilities;
use Pollora\Adi\Infrastructure\WordPress\MissionSchema;
use Pollora\Adi\Infrastructure\WordPress\RestMissions;
use Pollora\Adi\Infrastructure\WordPress\RunSchema;
use Pollora\Adi\Infrastructure\WordPress\WpdbChangesetStore;
use Pollora\Adi\Infrastructure\WordPress\WpdbKillSwitch;
use Pollora\Adi\Infrastructure\WordPress\WpdbRunJournal;

require_once __DIR__.'/mission.php';
require_once __DIR__.'/undo.php';

beforeEach(function (): void {
    global $wpdb, $wp_rest_server;

    (new RunSchema($wpdb))->install();
    (new MissionSchema($wpdb))->install();
    (new Capabilities)->install();

    foreach (['adi_missions', 'adi_workflows', 'adi_runs', 'adi_run_messages'] as $table) {
        $wpdb->query($wpdb->prepare('TRUNCATE TABLE %i', $wpdb->prefix.$table));
    }

    $this->previous = get_current_user_id();
    $this->site = new MissionSite($wpdb);
    $this->site->declare();

    $wp_rest_server = null;
    $site = $this->site;
    (new RestMissions(
        $site->missions,
        $site->store,
        $site->runs,
        static fn () => $site->start,
        static fn () => $site->decide,
        static fn () => new UndoMission($site->store, $site->runs, new WpdbChangesetStore($wpdb), new AgentAccount, undoRun()),
        journal: new WpdbRunJournal($wpdb),
    ))->register();
    rest_get_server();

    $this->as = function (string ...$capabilities): int {
        $user = wp_insert_user(['user_login' => 'mission-'.bin2hex(random_bytes(8)), 'user_pass' => wp_generate_password(), 'role' => 'subscriber']);

        foreach ($capabilities as $capability) {
            get_userdata($user)->add_cap($capability);
        }

        wp_set_current_user($user);

        return $user;
    };
    $this->call = static function (string $method, string $route, array $body = []): WP_REST_Response {
        $request = new WP_REST_Request($method, '/adi/v1'.$route);
        $request->set_header('content-type', 'application/json');
        $request->set_body($body === [] ? '' : (string) wp_json_encode($body));

        return rest_do_request($request);
    };
});

afterEach(function (): void {
    global $wp_rest_server;

    remove_all_actions('rest_api_init');
    add_action('rest_api_init', 'register_initial_settings', 10);
    add_action('rest_api_init', 'create_initial_rest_routes', 99);
    $wp_rest_server = null;
    wp_set_current_user($this->previous);
});

it('shows what is declared, with its diagram, to who may look', function (): void {
    wp_set_current_user(0);
    expect(($this->call)('GET', '/missions')->get_status())->toBe(401);

    ($this->as)(Capability::View->value);
    $data = ($this->call)('GET', '/missions')->get_data();

    expect($data['missions'][0]['id'])->toBe('digest')
        ->and($data['problems'])->toBe([])
        ->and($data['missions'][0]['diagram'])->toStartWith('graph TD')->toContain('s0["left"]')->toContain('s2{"review"}')->toContain('s0 --> s2')
        ->and(($this->call)('GET', '/missions/digest/diagram')->get_data()['mermaid'])->toBe($data['missions'][0]['diagram'])
        ->and(($this->call)('GET', '/missions/unknown/diagram')->get_status())->toBe(404)
        ->and(($this->call)('POST', '/missions/digest/start')->get_status())->toBe(403);
});

it('starts a mission in the name of who asks, and leads it to its end', function (): void {
    $site = $this->site;
    $starter = ($this->as)(Capability::View->value, Capability::RunTasks->value, Capability::Approve->value);
    $started = ($this->call)('POST', '/missions/digest/start');
    $id = $started->get_data()['id'];

    expect($started->get_status())->toBe(201)
        ->and($started->get_data()['initiated_by'])->toBe($starter)
        ->and(($this->call)('POST', '/missions/unknown/start')->get_status())->toBe(404);

    $site->workflow->drive($id);
    $site->end($id, 'left', 'A private answer.');
    $site->end($id, 'right');
    $site->workflow->drive($id);

    // The decision of the site in this test is the stub of MissionSite: four eyes apply to user 1 only.
    ($this->as)(Capability::View->value);
    $seen = ($this->call)('GET', '/mission-runs/'.$id)->get_data();

    expect($seen['status'])->toBe('waiting')
        ->and($seen['steps'][0]['run']['status'])->toBe('completed')
        ->and($seen['steps'][0])->not->toHaveKey('result')
        ->and($seen)->not->toHaveKey('reason')
        ->and($seen['diagram'])->toStartWith('graph TD')
        ->and(($this->call)('POST', '/mission-runs/'.$id.'/checkpoints/review/approve')->get_status())->toBe(403);

    ($this->as)(Capability::View->value, Capability::Approve->value);

    expect(($this->call)('GET', '/mission-runs/'.$id)->get_data()['steps'][0]['result'])->toBe('A private answer.')
        ->and(($this->call)('POST', '/mission-runs/'.$id.'/undo')->get_status())->toBe(409)
        ->and(($this->call)('POST', '/mission-runs/'.$id.'/checkpoints/left/approve')->get_status())->toBe(409)
        ->and(($this->call)('POST', '/mission-runs/'.$id.'/checkpoints/review/approve')->get_status())->toBe(200)
        ->and(($this->call)('POST', '/mission-runs/'.$id.'/cancel')->get_data()['status'])->toBe('cancelled')
        ->and(($this->call)('POST', '/mission-runs/'.$id.'/cancel')->get_status())->toBe(409)
        ->and(($this->call)('POST', '/mission-runs/'.$id.'/undo')->get_data())->toBe(['complete' => true, 'steps' => []])
        ->and(($this->call)('POST', '/mission-runs/'.wp_generate_uuid4().'/cancel')->get_status())->toBe(404);

    $list = ($this->call)('GET', '/mission-runs');

    expect($list->get_data())->toHaveCount(1)
        ->and($list->get_headers()['X-WP-Total'])->toBe('1')
        ->and($list->get_data()[0])->toMatchArray(['mission' => 'digest', 'done' => 3, 'total' => 4]);
});

it('says an agent of a mission is stopped rather than starting it', function (): void {
    global $wpdb;

    ($this->as)(Capability::RunTasks->value);
    $switch = new WpdbKillSwitch($wpdb);
    $switch->stop('two');

    try {
        expect(($this->call)('POST', '/missions/digest/start')->get_status())->toBe(409);
    } finally {
        $switch->resume('two');
    }
});

it('says which actions of a step failed, and why to approvers only', function (): void {
    global $wpdb;

    $site = $this->site;
    ($this->as)(Capability::View->value, Capability::RunTasks->value);
    $id = ($this->call)('POST', '/missions/digest/start')->get_data()['id'];
    $site->workflow->drive($id);
    $runId = $site->end($id, 'left');
    $journal = new WpdbRunJournal($wpdb);
    $journal->record(new RunEvent($runId, RunEventType::ToolCalled, new DateTimeImmutable, ['ability' => 'it/gone', 'error' => 'Not allowed.']));
    $journal->record(new RunEvent($runId, RunEventType::ToolCalled, new DateTimeImmutable, ['ability' => 'it/gone', 'content' => 'done']));
    // As kept once its content is erased.
    $journal->record(new RunEvent($runId, RunEventType::ToolCalled, new DateTimeImmutable, ['ability' => 'it/erased', 'failed' => true]));

    $looking = ($this->call)('GET', '/mission-runs/'.$id)->get_data()['steps'];
    ($this->as)(Capability::View->value, Capability::Approve->value);
    $approving = ($this->call)('GET', '/mission-runs/'.$id)->get_data()['steps'];

    expect($looking[0]['failures'])->toBe([['ability' => 'it/gone', 'label' => 'it/gone'], ['ability' => 'it/erased', 'label' => 'it/erased']])
        ->and($approving[0]['failures'][0])->toBe(['ability' => 'it/gone', 'label' => 'it/gone', 'error' => 'Not allowed.'])
        ->and($looking[1]['failures'])->toBe([])
        ->and(($this->call)('GET', '/mission-runs')->get_data()[0]['failed_actions'])->toBe(2);
});
