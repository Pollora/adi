<?php

declare(strict_types=1);

use Pollora\Adi\AgentBuilder;
use Pollora\Adi\AgentRegistry;
use Pollora\Adi\Domain\Access\Capability;
use Pollora\Adi\Domain\Agent\Trigger;
use Pollora\Adi\Domain\Approval\Approval;
use Pollora\Adi\Domain\Change\Change;
use Pollora\Adi\Domain\Money;
use Pollora\Adi\Domain\Run\IdempotencyKey;
use Pollora\Adi\Domain\Run\Run;
use Pollora\Adi\Domain\Run\RunEvent;
use Pollora\Adi\Domain\Run\RunEventType;
use Pollora\Adi\Domain\Run\RunStatus;
use Pollora\Adi\Domain\Tool\ToolCall;
use Pollora\Adi\Infrastructure\WordPress\AgentAccount;
use Pollora\Adi\Infrastructure\WordPress\Capabilities;
use Pollora\Adi\Infrastructure\WordPress\LedgerSchema;
use Pollora\Adi\Infrastructure\WordPress\RestApi;
use Pollora\Adi\Infrastructure\WordPress\RunSchema;
use Pollora\Adi\Infrastructure\WordPress\WpdbApprovalStore;
use Pollora\Adi\Infrastructure\WordPress\WpdbBudgetLedger;
use Pollora\Adi\Infrastructure\WordPress\WpdbChangesetStore;
use Pollora\Adi\Infrastructure\WordPress\WpdbKillSwitch;
use Pollora\Adi\Infrastructure\WordPress\WpdbRunJournal;
use Pollora\Adi\Infrastructure\WordPress\WpdbRunStore;

/** Text that only the content of a run holds. */
const SECRET = 'only-for-approvers';

beforeEach(function (): void {
    global $wpdb, $wp_rest_server;

    (new RunSchema($wpdb))->install();
    (new Capabilities)->install();
    $this->previous = get_current_user_id();
    $suffix = bin2hex(random_bytes(6));
    $this->agent = 'it-'.$suffix;

    $agents = new AgentRegistry;
    $agents->add((new AgentBuilder($this->agent))->instructions('Secret instructions.')->uses('it/write'));
    // Declared wrong: its class of output does not exist.
    $agents->add((new AgentBuilder('broken-'.$suffix))->instructions('')->uses('it/write'));
    $runs = new WpdbRunStore($wpdb);
    $journal = new WpdbRunJournal($wpdb);
    $approvals = new WpdbApprovalStore($wpdb);
    $changesets = new WpdbChangesetStore($wpdb);

    $run = Run::queue(wp_generate_uuid4(), $this->agent, Trigger::manual(), IdempotencyKey::for($this->agent, Trigger::manual()), new DateTimeImmutable, ['note' => SECRET], 1);
    $runs->add($run);
    $running = $runs->update($run->become(RunStatus::Running, new DateTimeImmutable));
    $runs->update($running->become(RunStatus::AwaitingApproval, new DateTimeImmutable, SECRET));
    $call = new ToolCall('1', 'it/write', ['value' => SECRET], position: 1, index: 0);
    $journal->record(new RunEvent($run->id, RunEventType::ToolStarted, new DateTimeImmutable, ['ability' => 'it/write', 'arguments' => ['value' => SECRET]]));
    $approvals->request(Approval::of($run->id, 1, 0, $call, new DateTimeImmutable));
    $changesets->propose($run->id, $call, 0, new Change('post', '1', ['post_title' => SECRET], ['post_title' => 'New']));
    $this->run = $run->id;

    $wp_rest_server = null;
    (new RestApi($agents, $runs, $journal, $approvals, $changesets))->register();
    rest_get_server();

    $this->as = function (string ...$capabilities) use ($suffix): int {
        $user = wp_insert_user(['user_login' => 'rest-'.$suffix.'-'.bin2hex(random_bytes(4)), 'user_pass' => wp_generate_password(), 'role' => 'subscriber']);

        foreach ($capabilities as $capability) {
            get_userdata($user)->add_cap($capability);
        }

        wp_set_current_user($user);

        return $user;
    };
    $this->get = static function (string $route, array $query = []): WP_REST_Response {
        $request = new WP_REST_Request('GET', '/adi/v1'.$route);
        $request->set_query_params($query);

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

/** Each route, with the only right that opens it. */
function restReads(string $run, string $agent): array
{
    return [
        '/agents' => Capability::View,
        "/agents/{$agent}" => Capability::View,
        '/runs' => Capability::View,
        "/runs/{$run}" => Capability::View,
        "/runs/{$run}/changes" => Capability::Approve,
        '/approvals' => Capability::Approve,
        '/tasks/agents' => Capability::RunTasks,
    ];
}

it('expects a right on every route of the namespace', function (): void {
    $registered = array_filter(array_keys(rest_get_server()->get_routes('adi/v1')), static fn (string $route): bool => $route !== '/adi/v1');

    expect($registered)->toHaveCount(count(restReads($this->run, $this->agent)));

    foreach (array_keys(restReads($this->run, $this->agent)) as $path) {
        expect(array_filter($registered, static fn (string $route): bool => preg_match('#^'.$route.'$#', '/adi/v1'.$path) === 1))->toHaveCount(1);
    }
});

it('opens each route to its right alone', function (): void {
    $routes = restReads($this->run, $this->agent);

    wp_set_current_user(0);

    foreach (array_keys($routes) as $path) {
        expect(($this->get)($path)->get_status())->toBe(401);
    }

    ($this->as)();

    foreach (array_keys($routes) as $path) {
        expect(($this->get)($path)->get_status())->toBe(403);
    }

    foreach (Capability::cases() as $capability) {
        ($this->as)($capability->value);

        foreach ($routes as $path => $needed) {
            expect([$capability->value, $path, ($this->get)($path)->get_status()])->toBe([$capability->value, $path, $capability === $needed ? 200 : 403]);
        }
    }
});

it('opens nothing to the user of an agent, whatever its role', function (): void {
    $user = (new AgentAccount)->id($this->agent);
    get_userdata($user)->set_role('administrator');
    wp_set_current_user($user);

    foreach (array_keys(restReads($this->run, $this->agent)) as $path) {
        expect(($this->get)($path)->get_status())->toBe(403);
    }
});

it('keeps what a run holds for those who approve', function (): void {
    ($this->as)('adi_view');
    $seen = ($this->get)("/runs/{$this->run}")->get_data();

    expect(wp_json_encode($seen))->not->toContain(SECRET)
        ->and($seen)->not->toHaveKey('inputs')
        ->and($seen['events'][0]['type'])->toBe('tool_started')
        ->and($seen['events'][0]['details']->ability)->toBe('it/write')
        ->and(wp_json_encode(($this->get)('/runs', ['agent' => $this->agent])->get_data()))->not->toContain(SECRET);

    ($this->as)('adi_view', 'adi_approve');

    expect(($this->get)("/runs/{$this->run}")->get_data()['inputs']->note)->toBe(SECRET)
        ->and(($this->get)("/runs/{$this->run}")->get_data()['reason'])->toBe(SECRET)
        ->and(($this->get)('/runs', ['agent' => $this->agent])->get_data()[0]['reason'])->toBe(SECRET)
        ->and(($this->get)("/runs/{$this->run}/changes")->get_data()[0]['before'])->toBe(['post_title' => SECRET])
        ->and(array_column(($this->get)('/approvals', ['per_page' => 100])->get_data(), 'run'))->toContain($this->run);
});

it('lists runs by page, filtered', function (): void {
    ($this->as)('adi_view');
    $found = ($this->get)('/runs', ['agent' => $this->agent, 'status' => 'awaiting_approval']);

    expect($found->get_data()[0]['id'])->toBe($this->run)
        ->and($found->get_headers()['X-WP-Total'])->toBe('1')
        ->and(($this->get)('/runs', ['agent' => $this->agent, 'status' => 'completed'])->get_data())->toBe([])
        ->and(($this->get)('/runs', ['agent' => $this->agent, 'page' => 2])->get_data())->toBe([])
        ->and(($this->get)('/runs', ['per_page' => 101])->get_status())->toBe(400)
        ->and(($this->get)('/runs', ['status' => 'nonsense'])->get_status())->toBe(400);
});

it('describes agents without their instructions, a broken one included', function (): void {
    ($this->as)('adi_view');
    $agents = ($this->get)('/agents')->get_data();

    expect(wp_json_encode($agents))->not->toContain('Secret instructions')
        ->and(array_column($agents, 'valid'))->toBe([true, false])
        ->and(($this->get)('/agents/nobody')->get_status())->toBe(404)
        ->and(($this->get)('/runs/'.wp_generate_uuid4())->get_status())->toBe(404)
        ->and(($this->get)('/runs/'.wp_generate_uuid4().'/changes')->get_status())->toBe(403);
});

it('says nothing of the database when it fails', function (): void {
    global $wpdb;

    ($this->as)('adi_view');
    $break = static fn (string $query): string => str_contains($query, 'adi_runs') ? 'SELECT nonsense FROM nowhere' : $query;
    add_filter('query', $break);
    $suppressed = $wpdb->suppress_errors(true);

    try {
        $response = ($this->get)('/runs');
    } finally {
        remove_filter('query', $break);
        $wpdb->suppress_errors($suppressed);
    }

    expect($response->get_status())->toBe(500)
        ->and(wp_json_encode($response->get_data()))->not->toContain('nowhere');
});

it('searches runs by date and by what they changed', function (): void {
    ($this->as)('adi_view', 'adi_approve');
    $found = fn (array $query): array => array_column(($this->get)('/runs', ['agent' => $this->agent] + $query)->get_data(), 'id');

    expect($found(['from' => gmdate('Y-m-d\TH:i:s\Z', time() - 60), 'to' => gmdate('Y-m-d\TH:i:s\Z', time() + 60)]))->toBe([$this->run])
        ->and($found(['from' => gmdate('Y-m-d\TH:i:s\Z', time() + 60)]))->toBe([])
        ->and($found(['to' => gmdate('Y-m-d\TH:i:s\Z', time() - 60)]))->toBe([])
        ->and($found(['object_type' => 'post', 'object_id' => '1']))->toBe([$this->run])
        ->and($found(['object_type' => 'post', 'object_id' => '2']))->toBe([])
        ->and($found(['object_type' => 'term']))->toBe([])
        ->and(($this->get)('/runs', ['object_id' => '1'])->get_status())->toBe(400);
});

it('lets only an approver search by what runs changed', function (): void {
    ($this->as)('adi_view');

    expect(($this->get)('/runs', ['object_type' => 'post'])->get_status())->toBe(403);
});

it('never sends what a run was given on a site that redacts', function (): void {
    global $wpdb, $wp_rest_server;

    remove_all_actions('rest_api_init');
    $wp_rest_server = null;
    $agents = new AgentRegistry;
    $agents->add((new AgentBuilder($this->agent))->instructions('Secret instructions.'));
    (new RestApi($agents, new WpdbRunStore($wpdb), new WpdbRunJournal($wpdb), new WpdbApprovalStore($wpdb), new WpdbChangesetStore($wpdb), redacted: true))->register();
    rest_get_server();
    ($this->as)('adi_view', 'adi_approve');

    expect(($this->get)("/runs/{$this->run}")->get_data())->not->toHaveKey('inputs');
});

it('says where the site and each agent stand', function (): void {
    global $wpdb, $wp_rest_server;

    remove_all_actions('rest_api_init');
    $wp_rest_server = null;
    (new LedgerSchema($wpdb))->install();
    $agents = new AgentRegistry;
    $agents->add((new AgentBuilder($this->agent))->instructions('Secret instructions.')->uses('it/write'));
    $switch = new WpdbKillSwitch($wpdb);
    (new RestApi($agents, new WpdbRunStore($wpdb), new WpdbRunJournal($wpdb), new WpdbApprovalStore($wpdb), new WpdbChangesetStore($wpdb), budgets: new WpdbBudgetLedger($wpdb, Money::of(5)), killSwitch: $switch))->register();
    rest_get_server();
    ($this->as)('adi_view');
    $since = gmdate('Y-m-d\\TH:i:s\\Z', time() - 60);
    $status = fn (): array => ($this->get)('/status', ['since' => $since])->get_data();
    $pending = (new WpdbApprovalStore($wpdb))->pendingCount();
    $agent = ($this->get)("/agents/{$this->agent}")->get_data();

    expect($pending)->toBeGreaterThanOrEqual(1)
        ->and($status()['pending_approvals'])->toBe($pending)
        ->and($status()['runs']['awaiting_approval'])->toBeGreaterThanOrEqual(1)
        ->and($status()['month']['cap_micros'])->toBe(5_000_000)
        ->and(wp_json_encode($status()))->not->toContain(SECRET)
        ->and($agent['origin'])->toBe('code')
        ->and($agent['stopped'])->toBeFalse()
        ->and($agent['last_run']['id'])->toBe($this->run)
        ->and($agent['month']['spent_micros'])->toBe(0);

    try {
        $switch->stop($this->agent);
        expect(($this->get)("/agents/{$this->agent}")->get_data()['stopped'])->toBeTrue()
            ->and($status()['stopped'])->toBeFalse();
        $switch->stop();
        expect($status()['stopped'])->toBeTrue();
    } finally {
        $switch->resume();
        $switch->resume($this->agent);
    }

    ($this->as)();
    expect(($this->get)('/status', ['since' => $since])->get_status())->toBe(403);
});
