<?php

declare(strict_types=1);

use Pollora\Adi\AgentBuilder;
use Pollora\Adi\AgentRegistry;
use Pollora\Adi\Attributes\EstimatedTimeSaved;
use Pollora\Adi\Domain\Access\Capability;
use Pollora\Adi\Domain\Agent\Trigger;
use Pollora\Adi\Domain\Run\IdempotencyKey;
use Pollora\Adi\Domain\Run\Run;
use Pollora\Adi\Domain\Run\RunEvent;
use Pollora\Adi\Domain\Run\RunEventType;
use Pollora\Adi\Domain\Run\RunStatus;
use Pollora\Adi\Infrastructure\WordPress\Capabilities;
use Pollora\Adi\Infrastructure\WordPress\RestUsage;
use Pollora\Adi\Infrastructure\WordPress\RunSchema;
use Pollora\Adi\Infrastructure\WordPress\WpdbRunJournal;
use Pollora\Adi\Infrastructure\WordPress\WpdbRunStore;
use Pollora\Adi\Infrastructure\WordPress\WpdbUsageReader;
use Pollora\Adi\MissionRegistry;

beforeEach(function (): void {
    global $wpdb, $wp_rest_server;

    (new RunSchema($wpdb))->install();
    (new Capabilities)->install();

    foreach (['adi_runs', 'adi_run_events'] as $table) {
        $wpdb->query($wpdb->prepare('TRUNCATE TABLE %i', $wpdb->prefix.$table));
    }

    $this->previous = get_current_user_id();
    $wp_rest_server = null;
    $agents = new AgentRegistry;
    $writer = (new AgentBuilder('writer'))->label('=Writer, "the"')->instructions('Write.');
    (new EstimatedTimeSaved(5))->applyTo($writer);
    $agents->add($writer);
    (new RestUsage($agents, new MissionRegistry, static fn (): WpdbUsageReader => new WpdbUsageReader($wpdb, 2), new DateTimeZone('Europe/Paris')))->register();
    rest_get_server();

    // A run started at this moment (UTC), ended so, after these calls and decisions.
    $this->run = function (string $at, RunStatus $status, array $costs, array $decisions = [], string $agent = 'writer', ?Trigger $trigger = null, bool $dryRun = false) use ($wpdb): void {
        $trigger ??= Trigger::manual();
        $store = new WpdbRunStore($wpdb);
        $queuedAt = new DateTimeImmutable($at, new DateTimeZone('UTC'));
        $run = Run::queue(wp_generate_uuid4(), $agent, $trigger, IdempotencyKey::for($agent, $trigger, occurrence: wp_generate_uuid4()), $queuedAt, dryRun: $dryRun);
        $store->add($run);
        $running = $store->update($run->become(RunStatus::Running, $queuedAt));
        $store->update($running->become($status, $queuedAt));
        $journal = new WpdbRunJournal($wpdb);

        foreach ($costs as $cost) {
            $journal->record(new RunEvent($run->id, RunEventType::ModelCalled, $queuedAt, ['provider' => 'p', 'model' => 'm', 'cost' => $cost]));
        }

        foreach ($decisions as $decision) {
            $journal->record(new RunEvent($run->id, RunEventType::ApprovalDecided, $queuedAt, $decision));
        }
    };

    $user = wp_insert_user(['user_login' => 'usage-'.bin2hex(random_bytes(8)), 'user_pass' => wp_generate_password(), 'role' => 'subscriber']);
    get_userdata($user)->add_cap(Capability::View->value);
    wp_set_current_user($user);
});

afterEach(function (): void {
    global $wp_rest_server;

    remove_all_actions('rest_api_init');
    remove_all_filters('rest_pre_serve_request');
    add_action('rest_api_init', 'register_initial_settings', 10);
    add_action('rest_api_init', 'create_initial_rest_routes', 99);
    $wp_rest_server = null;
    wp_set_current_user($this->previous);
});

function usage(array $query): WP_REST_Response
{
    $request = new WP_REST_Request('GET', '/adi/v1/usage');
    $request->set_query_params($query);

    return rest_do_request($request);
}

it('totals what the journal holds, by month of the site, agent and mission', function (): void {
    ($this->run)('2030-03-10 10:00:00', RunStatus::Completed, [100, 50], [['approved' => true], ['approved' => true, 'edited' => true], ['approved' => false]]);
    // Billed although the run failed, and counted.
    ($this->run)('2030-03-11 10:00:00', RunStatus::Failed, [30]);
    // Still April in UTC at this hour, already May in Paris.
    ($this->run)('2030-04-30 23:00:00', RunStatus::Completed, [7]);
    ($this->run)('2030-03-12 10:00:00', RunStatus::Completed, [20], trigger: Trigger::mission('launch'));
    ($this->run)('2030-03-13 10:00:00', RunStatus::Completed, [9], [['approved' => true]], dryRun: true);
    ($this->run)('2030-03-14 10:00:00', RunStatus::Completed, [4], agent: 'gone', trigger: Trigger::evaluation('default'), dryRun: true);

    $rows = usage(['from' => '2030-03', 'to' => '2030-05'])->get_data()['rows'];

    expect(array_map(static fn (array $row): array => [$row['month'], $row['agent'], $row['mission'], $row['runs'], $row['completed'], $row['failed'], $row['decisions'], $row['approved'], $row['cost_micros'], $row['test_cost_micros'], $row['saved_minutes']], $rows))->toBe([
        ['2030-03', 'gone', null, 0, 0, 0, 0, 0, 0, 4, null],
        ['2030-03', 'writer', null, 2, 1, 1, 3, 1, 180, 9, 5],
        ['2030-03', 'writer', 'launch', 1, 1, 0, 0, 0, 20, 0, 5],
        ['2030-05', 'writer', null, 1, 1, 0, 0, 0, 7, 0, 5],
    ]);
});

it('gives the same rows as a file no spreadsheet will run', function (): void {
    ($this->run)('2030-03-10 10:00:00', RunStatus::Completed, [1500000]);

    $answer = usage(['from' => '2030-03', 'to' => '2030-03', 'format' => 'csv']);
    $request = new WP_REST_Request('GET', '/adi/v1/usage');
    $request->set_query_params(['format' => 'csv']);
    ob_start();
    $served = apply_filters('rest_pre_serve_request', false, $answer, $request, rest_get_server());
    $sent = ob_get_clean();

    expect($served)->toBeTrue()
        ->and($sent)->toBe("month,agent,agent_label,mission,runs,completed,failed,finished,decisions,approved_as_proposed,cost,test_cost,saved_minutes\r\n2030-03,writer,\"'=Writer, \"\"the\"\"\",,1,1,0,1,0,0,1.500000,0.000000,5\r\n")
        ->and($answer->get_headers()['Content-Type'])->toBe('text/csv; charset=utf-8');
});

it('refuses a period out of order, too long or badly written, and who may not look', function (): void {
    expect(usage(['from' => '2030-05', 'to' => '2030-04'])->get_status())->toBe(400)
        ->and(usage(['from' => '2029-01', 'to' => '2030-03'])->get_status())->toBe(400)
        ->and(usage(['from' => '2030-13'])->get_status())->toBe(400);

    wp_set_current_user(0);

    expect(usage([])->get_status())->toBe(401);
});
