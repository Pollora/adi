<?php

declare(strict_types=1);

use Pollora\Adi\AgentBuilder;
use Pollora\Adi\AgentRegistry;
use Pollora\Adi\Application\ApplyChangeset;
use Pollora\Adi\Application\CancelRun;
use Pollora\Adi\Application\DecideApproval;
use Pollora\Adi\Application\SettleRun;
use Pollora\Adi\Application\StartRun;
use Pollora\Adi\Application\UndoRun;
use Pollora\Adi\Domain\Access\Capability;
use Pollora\Adi\Domain\Agent\Trigger;
use Pollora\Adi\Domain\Approval\Approval;
use Pollora\Adi\Domain\Port\Dispatcher;
use Pollora\Adi\Domain\Run\IdempotencyKey;
use Pollora\Adi\Domain\Run\Run;
use Pollora\Adi\Domain\Run\RunStatus;
use Pollora\Adi\Domain\Tool\ToolCall;
use Pollora\Adi\Infrastructure\WordPress\AbilityToolGateway;
use Pollora\Adi\Infrastructure\WordPress\AgentAccount;
use Pollora\Adi\Infrastructure\WordPress\Capabilities;
use Pollora\Adi\Infrastructure\WordPress\RestActions;
use Pollora\Adi\Infrastructure\WordPress\RunSchema;
use Pollora\Adi\Infrastructure\WordPress\WpChangeReversal;
use Pollora\Adi\Infrastructure\WordPress\WpdbApprovalStore;
use Pollora\Adi\Infrastructure\WordPress\WpdbChangesetStore;
use Pollora\Adi\Infrastructure\WordPress\WpdbKillSwitch;
use Pollora\Adi\Infrastructure\WordPress\WpdbRunJournal;
use Pollora\Adi\Infrastructure\WordPress\WpdbRunStore;

require_once __DIR__.'/run.php';
require_once __DIR__.'/undo.php';

beforeEach(function (): void {
    global $wpdb, $wp_rest_server;

    (new RunSchema($wpdb))->install();
    (new Capabilities)->install();
    $this->previous = get_current_user_id();
    $suffix = bin2hex(random_bytes(6));
    $this->agent = 'it-'.$suffix;
    $ability = 'it/undo-'.$suffix;
    registerUndoableAbility($ability);
    $agents = new AgentRegistry;
    $agents->add((new AgentBuilder($this->agent))->instructions('Write.')->uses($ability));
    $account = new AgentAccount;
    $user = $account->id($this->agent);
    get_userdata($user)->add_cap('edit_posts');
    get_userdata($user)->add_cap('edit_others_posts');
    $this->post = wp_insert_post(['post_title' => 'Old', 'post_status' => 'draft']);

    $runs = new WpdbRunStore($wpdb);
    $journal = new WpdbRunJournal($wpdb);
    $approvals = new WpdbApprovalStore($wpdb);
    $changesets = new WpdbChangesetStore($wpdb);
    $killSwitch = new WpdbKillSwitch($wpdb);
    $gateway = new AbilityToolGateway($agents, changesets: $changesets);
    $dispatcher = new class implements Dispatcher
    {
        public function dispatch(string $runId): void {}
    };
    // Declared wrong: no instructions.
    $agents->add((new AgentBuilder('broken-'.$suffix))->instructions('')->uses($ability));
    $this->broken = 'broken-'.$suffix;
    $this->changesets = $changesets;
    $this->runs = $runs;
    $this->approvals = $approvals;
    $this->wire = function (bool $fourEyes = false, bool $passwords = false) use ($agents, $runs, $journal, $approvals, $changesets, $killSwitch, $gateway, $dispatcher, $account): void {
        global $wp_rest_server;

        remove_all_actions('rest_api_init');
        $wp_rest_server = null;
        (new RestActions(
            $agents,
            $runs,
            $approvals,
            static fn (): StartRun => new StartRun($agents, $runs, $dispatcher, $killSwitch),
            static fn (): DecideApproval => new DecideApproval($runs, $journal, $approvals, $account, new SettleRun($runs, $journal, $approvals, $dispatcher), fourEyes: $fourEyes),
            static fn (): ApplyChangeset => new ApplyChangeset($agents, $runs, $journal, $changesets, $gateway, $account, $killSwitch, fourEyes: $fourEyes),
            static fn (): UndoRun => new UndoRun($runs, $journal, $changesets, new WpChangeReversal, $account),
            $account,
            $passwords,
            static fn (): CancelRun => new CancelRun($runs, $journal, $account),
        ))->register();
        rest_get_server();
    };
    ($this->wire)();

    $this->as = function (string ...$capabilities) use ($suffix): int {
        $user = wp_insert_user(['user_login' => 'act-'.$suffix.'-'.bin2hex(random_bytes(4)), 'user_pass' => wp_generate_password(), 'role' => 'subscriber']);

        foreach ($capabilities as $capability) {
            get_userdata($user)->add_cap($capability);
        }

        wp_set_current_user($user);

        return $user;
    };
    $this->post_to = static function (string $route, array $body = []): WP_REST_Response {
        $request = new WP_REST_Request('POST', '/adi/v1'.$route);
        $request->set_body_params($body);

        return rest_do_request($request);
    };
    $this->title = function (): string {
        clean_post_cache($this->post);

        return get_post($this->post)->post_title;
    };

    /** A run waiting for one approval, asked for by this user. */
    $this->waiting = function (?int $initiator = null) use ($runs, $approvals, $ability): array {
        $run = Run::queue(wp_generate_uuid4(), $this->agent, Trigger::manual(), IdempotencyKey::for($this->agent, Trigger::manual(), occurrence: uniqid('', true)), new DateTimeImmutable, initiatedBy: $initiator);
        $runs->add($run);
        $runs->update($runs->update($run->become(RunStatus::Running, new DateTimeImmutable))->become(RunStatus::AwaitingApproval, new DateTimeImmutable));
        $approval = Approval::of($run->id, 1, 0, new ToolCall('1', $ability, ['id' => $this->post], position: 1, index: 0), new DateTimeImmutable);
        $approvals->request($approval);

        return [$run->id, $approval->id];
    };

    /** A completed run that wrote the title, or only proposed to. */
    $this->ran = function (bool $dryRun = false, ?int $initiator = null) use ($runs, $gateway, $ability): string {
        $run = Run::queue(wp_generate_uuid4(), $this->agent, Trigger::manual(), IdempotencyKey::for($this->agent, Trigger::manual(), occurrence: uniqid('', true)), new DateTimeImmutable, initiatedBy: $initiator, dryRun: $dryRun);
        $runs->add($run);
        $call = new ToolCall('1', $ability, ['id' => $this->post, 'field' => 'post_title', 'value' => 'New'], position: 1, index: 0);
        expect(($dryRun ? $gateway->simulate($call, $run) : $gateway->execute($call, $run))->error)->toBeNull();
        $runs->update($runs->update($run->become(RunStatus::Running, new DateTimeImmutable))->become(RunStatus::Completed, new DateTimeImmutable));

        return $run->id;
    };

    /** Each write route, with what it would change. */
    $this->routes = function (): array {
        [, $first] = ($this->waiting)();
        [, $second] = ($this->waiting)();
        $written = ($this->ran)();
        $proposed = ($this->ran)(true);
        [$third] = ($this->waiting)();
        $this->cancellable = $third;

        return [
            '/tasks' => [Capability::RunTasks, ['agent' => $this->agent], 201],
            "/approvals/{$first}/approve" => [Capability::Approve, [], 200],
            "/approvals/{$second}/refuse" => [Capability::Approve, [], 200],
            // Both runs are on one post: the undo would make what was proposed stale.
            "/runs/{$proposed}/apply" => [Capability::Approve, [], 200],
            "/runs/{$written}/undo" => [Capability::Approve, [], 200],
            "/runs/{$third}/cancel" => [Capability::Approve, [], 200],
        ];
    };
    $this->untouched = function (array $routes): void {
        global $wpdb;

        foreach (array_keys($routes) as $path) {
            if (preg_match('#^/approvals/([^/]+)/#', $path, $found) === 1) {
                expect($this->approvals->find($found[1])->approved)->toBeNull();
            }
        }

        $proposed = (new RunSchema($wpdb))->changesets();

        expect($this->runs->find($this->cancellable)->status)->toBe(RunStatus::AwaitingApproval)
            ->and(($this->title)())->toBe('New')
            ->and((int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i c INNER JOIN %i r ON r.id = c.run_id WHERE r.agent_id = %s AND c.status = %s', $proposed, (new RunSchema($wpdb))->runs(), $this->agent, 'pending')))->toBe(1)
            ->and((int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE agent_id = %s', (new RunSchema($wpdb))->runs(), $this->agent)))->toBe(5);
    };
});

afterEach(function (): void {
    global $wp_rest_server, $wp_rest_application_password_uuid;

    remove_all_actions('rest_api_init');
    add_action('rest_api_init', 'register_initial_settings', 10);
    add_action('rest_api_init', 'create_initial_rest_routes', 99);
    $wp_rest_server = null;
    $wp_rest_application_password_uuid = null;
    wp_set_current_user($this->previous);
    wp_delete_post($this->post, true);
});

it('expects a right on every write route of the namespace', function (): void {
    $routes = array_keys(($this->routes)());
    $registered = array_filter(array_keys(rest_get_server()->get_routes('adi/v1')), static fn (string $route): bool => $route !== '/adi/v1');

    expect($registered)->toHaveCount(count($routes));

    foreach ($routes as $path) {
        expect(array_filter($registered, static fn (string $route): bool => preg_match('#^'.$route.'$#', '/adi/v1'.$path) === 1))->toHaveCount(1);
    }
});

it('opens each write route to its right alone, and changes nothing otherwise', function (): void {
    $routes = ($this->routes)();
    $agentUser = (new AgentAccount)->id($this->agent);
    get_userdata($agentUser)->set_role('administrator');
    $refused = function (int $status) use ($routes): void {
        foreach ($routes as $path => [$needed, $body]) {
            expect([$path, ($this->post_to)($path, $body)->get_status()])->toBe([$path, $status]);
        }
    };

    wp_set_current_user(0);
    $refused(401);
    ($this->as)();
    $refused(403);
    wp_set_current_user($agentUser);
    $refused(403);

    foreach (Capability::cases() as $capability) {
        ($this->as)($capability->value);

        foreach ($routes as $path => [$needed, $body]) {
            if ($capability !== $needed) {
                expect([$capability->value, $path, ($this->post_to)($path, $body)->get_status()])->toBe([$capability->value, $path, 403]);
            }
        }
    }

    ($this->untouched)($routes);

    foreach ($routes as $path => [$needed, $body, $status]) {
        ($this->as)($needed->value);
        $response = ($this->post_to)($path, $body);
        expect([$path, $response->get_status()])->toBe([$path, $status]);
    }
});

it('gives a task in the name of the signed in person, whatever the request says', function (): void {
    $user = ($this->as)('adi_run_tasks');
    $response = ($this->post_to)('/tasks', ['agent' => $this->agent, 'inputs' => ['post' => 1], 'initiated_by' => 1, 'initiatedBy' => 1, 'key' => 'k1']);
    $run = $this->runs->find($response->get_data()['id']);

    expect($response->get_status())->toBe(201)
        ->and($run->initiatedBy)->toBe($user)
        ->and($run->inputs)->toBe(['post' => 1])
        ->and(($this->post_to)('/tasks', ['agent' => $this->agent, 'inputs' => ['post' => 1], 'key' => 'k1'])->get_status())->toBe(409)
        // Without a key, the same task can be given again.
        ->and(($this->post_to)('/tasks', ['agent' => $this->agent])->get_status())->toBe(201)
        ->and(($this->post_to)('/tasks', ['agent' => $this->agent])->get_status())->toBe(201)
        ->and(($this->post_to)('/tasks', ['agent' => 'nobody'])->get_status())->toBe(404)
        ->and(($this->post_to)('/tasks', ['agent' => 'Not An Id'])->get_status())->toBe(400)
        ->and(($this->post_to)('/tasks', [])->get_status())->toBe(400)
        ->and(($this->post_to)('/tasks', ['agent' => $this->broken])->get_data()['code'])->toBe('adi_agent_invalid');
});

it('applies what a dry run proposed', function (): void {
    ($this->as)('adi_approve');
    $proposed = ($this->ran)(true);

    expect(($this->title)())->toBe('Old');

    $response = ($this->post_to)("/runs/{$proposed}/apply");

    expect($response->get_status())->toBe(200)
        ->and($response->get_data())->toBe(['applied' => 1, 'calls' => 1, 'complete' => true, 'error' => null])
        ->and(($this->title)())->toBe('New');
});

it('leaves decisions to a person in their browser, unless the site says otherwise', function (): void {
    global $wp_rest_application_password_uuid;

    $routes = ($this->routes)();
    ($this->as)('adi_approve', 'adi_run_tasks');
    $wp_rest_application_password_uuid = wp_generate_uuid4();

    foreach ($routes as $path => [$needed, $body, $status]) {
        if ($needed === Capability::Approve) {
            expect([$path, ($this->post_to)($path, $body)->get_status()])->toBe([$path, 403]);
        }
    }

    ($this->untouched)($routes);
    expect(($this->post_to)('/tasks', ['agent' => $this->agent])->get_status())->toBe(201);

    ($this->wire)(passwords: true);
    $approve = array_key_first(array_slice($routes, 1, 1));

    expect(($this->post_to)($approve)->get_status())->toBe(200);
});

it('refuses with four eyes who asked for the run, on approval and on apply', function (): void {
    ($this->wire)(fourEyes: true);
    $user = ($this->as)('adi_approve', 'edit_posts', 'edit_others_posts');
    [, $approval] = ($this->waiting)($user);
    $proposed = ($this->ran)(true, $user);

    expect(($this->post_to)("/approvals/{$approval}/approve")->get_status())->toBe(403)
        ->and(($this->post_to)("/runs/{$proposed}/apply")->get_status())->toBe(403)
        ->and($this->approvals->find($approval)->approved)->toBeNull()
        ->and(($this->title)())->toBe('Old')
        ->and(($this->post_to)("/approvals/{$approval}/refuse")->get_status())->toBe(200);
});

it('says what went wrong with a decision, an apply and an undo', function (): void {
    ($this->as)('adi_approve');
    [, $approval] = ($this->waiting)();
    $written = ($this->ran)();
    $missing = wp_generate_uuid4();

    expect(($this->post_to)("/approvals/{$missing}/approve")->get_status())->toBe(404)
        ->and(($this->post_to)("/runs/{$missing}/apply")->get_status())->toBe(404)
        ->and(($this->post_to)("/runs/{$missing}/undo")->get_status())->toBe(404)
        ->and(($this->post_to)("/approvals/{$approval}/approve", ['comment' => 'Checked.'])->get_data())->toBe(['id' => $approval, 'approved' => true])
        ->and(($this->post_to)("/approvals/{$approval}/approve")->get_status())->toBe(409)
        // It wrote: there is nothing left to apply.
        ->and(($this->post_to)("/runs/{$written}/apply")->get_status())->toBe(409);

    wp_update_post(['ID' => $this->post, 'post_title' => 'Edited by someone']);
    $conflict = ($this->post_to)("/runs/{$written}/undo");

    expect($conflict->get_status())->toBe(409)
        ->and($conflict->get_data()['data']['conflicts'])->toHaveCount(1)
        ->and(($this->title)())->toBe('Edited by someone');

    wp_update_post(['ID' => $this->post, 'post_title' => 'New']);

    expect(($this->post_to)("/runs/{$written}/undo")->get_data())->toBe(['restored' => 1, 'complete' => true, 'unrestored' => [], 'conflicts' => []])
        ->and(($this->post_to)("/runs/{$written}/undo")->get_status())->toBe(409);
});

it('cancels a waiting run once, and takes its request off the inbox', function (): void {
    [$run, $approval] = ($this->waiting)();
    ($this->as)('adi_approve');

    expect(($this->post_to)("/runs/{$run}/cancel")->get_data()['status'])->toBe('cancelled')
        ->and(array_column($this->approvals->pending(100), 'id'))->not->toContain($approval)
        ->and(($this->post_to)("/runs/{$run}/cancel")->get_status())->toBe(409)
        ->and(($this->post_to)('/runs/'.wp_generate_uuid4().'/cancel')->get_status())->toBe(404);
});
