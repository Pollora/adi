<?php

declare(strict_types=1);

use Pollora\Adi\AgentBuilder;
use Pollora\Adi\AgentRegistry;
use Pollora\Adi\Application\StartRun;
use Pollora\Adi\Attributes\Agent;
use Pollora\Adi\BaseAgent;
use Pollora\Adi\Domain\Agent\Trigger;
use Pollora\Adi\Infrastructure\WordPress\AgentAccount;
use Pollora\Adi\Infrastructure\WordPress\RunCommand;
use Pollora\Adi\Infrastructure\WordPress\RunScheduler;
use Pollora\Adi\Infrastructure\WordPress\RunSchema;
use Pollora\Adi\Infrastructure\WordPress\Triggers;
use Pollora\Adi\Infrastructure\WordPress\WpCronDispatcher;
use Pollora\Adi\Infrastructure\WordPress\WpdbKillSwitch;
use Pollora\Adi\Infrastructure\WordPress\WpdbRunStore;

if (! class_exists('WP_CLI')) {
    final class WP_CLI
    {
        /** @var list<array{string, string}> */
        public static array $said = [];

        /** @var array<string, object> */
        public static array $commands = [];

        public static function add_command(string $name, object $command): void
        {
            self::$commands[$name] = $command;
        }

        public static function success(string $message): void
        {
            self::$said[] = ['success', $message];
        }

        public static function error(string $message): void
        {
            self::$said[] = ['error', $message];
        }
    }
}

beforeEach(function (): void {
    global $wpdb;

    (new RunSchema($wpdb))->install();
    $wpdb->query($wpdb->prepare('TRUNCATE TABLE %i', (new RunSchema($wpdb))->runs()));
    $suffix = bin2hex(random_bytes(4));
    $this->hook = 'adi_it_'.$suffix;
    $this->agent = 'it-'.$suffix;
    $this->agents = new AgentRegistry;
    $this->start = fn (): StartRun => new StartRun($this->agents, new WpdbRunStore($wpdb), new WpCronDispatcher, new WpdbKillSwitch($wpdb));
    $this->user = get_current_user_id();
});

afterEach(function (): void {
    remove_all_actions(Triggers::SCHEDULE_HOOK);
    remove_all_actions($this->hook ?? '');
    wp_unschedule_hook(Triggers::SCHEDULE_HOOK);
    wp_unschedule_hook(RunScheduler::EXECUTE_HOOK);
    (new WpdbKillSwitch($GLOBALS['wpdb']))->resume($this->agent);
    wp_set_current_user($this->user);
    WP_CLI::$said = [];
});

#[Agent('it-unreadable')]
final class UnreadableTriggersAgent extends BaseAgent
{
    public function instructions(): string
    {
        return 'Work.';
    }

    public function configure(AgentBuilder $agent): void
    {
        throw new RuntimeException('secret of the site');
    }
}

function adi(string $id): AgentBuilder
{
    return (new AgentBuilder($id))->instructions('Work.');
}

/** Bind what was declared, as a new request would. */
function bindTriggers(object $test): Triggers
{
    remove_all_actions($test->hook);
    remove_all_actions(Triggers::SCHEDULE_HOOK);
    $triggers = new Triggers($test->agents, $test->start);
    $triggers->register();

    return $triggers;
}

/** @return list<array<string, mixed>> */
function queuedRuns(string $agent): array
{
    global $wpdb;

    return $wpdb->get_results($wpdb->prepare('SELECT * FROM %i WHERE agent_id = %s ORDER BY queued_at', (new RunSchema($wpdb))->runs(), $agent), ARRAY_A);
}

it('queues a run when the action fires, once in a request, and leaves a filtered value alone', function (): void {
    $this->agents->add(adi($this->agent)->on(Trigger::action($this->hook)));
    bindTriggers($this);

    expect(apply_filters($this->hook, 'kept value'))->toBe('kept value');
    apply_filters($this->hook, 'kept value');

    $runs = queuedRuns($this->agent);
    expect($runs)->toHaveCount(1)
        ->and($runs[0]['status'])->toBe('queued')
        ->and($runs[0]['initiated_by'])->toBeNull()
        ->and(wp_next_scheduled(RunScheduler::EXECUTE_HOOK, [$runs[0]['id']]))->not->toBeFalse();

    bindTriggers($this);
    do_action($this->hook, 'kept value');

    expect(queuedRuns($this->agent))->toHaveCount(2);
});

it('tells the run which objects the hook was about, never their secrets', function (): void {
    $this->agents->add(adi($this->agent)->on(Trigger::action($this->hook)));
    bindTriggers($this);
    $user = get_userdata(1);
    $post = get_post(wp_insert_post(['post_title' => 'Private title', 'post_status' => 'publish']));

    do_action($this->hook, $post, $user, 'publish', 'someone@example.com', ['user_pass' => 'hunter2'], 7, 'hunter2', 'k9Qf3LmZ82xTaPw0bVnE', 'category');

    $inputs = queuedRuns($this->agent)[0]['inputs'];
    expect(json_decode($inputs, true)['arguments'])->toBe([
        ['type' => 'post', 'id' => $post->ID], ['type' => 'user', 'id' => 1], 'publish', ['type' => 'text'], ['type' => 'list'], 7, ['type' => 'text'], ['type' => 'text'], 'category',
    ])->and($inputs)->not->toContain($user->user_pass)->not->toContain('hunter2')->not->toContain('k9Qf3LmZ82xTaPw0bVnE')->not->toContain('Private title');
});

it('starts only on the value asked for, and not on a post WordPress prepares', function (): void {
    $this->agents->add(adi($this->agent)->on(Trigger::action($this->hook, 'publish')));
    bindTriggers($this);
    $draft = new WP_Post((object) ['ID' => 5, 'post_status' => 'auto-draft', 'post_type' => 'post']);

    do_action($this->hook, 'draft');
    do_action($this->hook, 'publish', $draft);
    expect(queuedRuns($this->agent))->toBeEmpty();

    do_action($this->hook, 'publish');
    expect(queuedRuns($this->agent))->toHaveCount(1);
});

it('is not started by what an agent does', function (): void {
    $this->agents->add(adi($this->agent)->on(Trigger::action($this->hook)));
    bindTriggers($this);

    add_action(RunScheduler::EXECUTE_HOOK, $during = fn () => do_action($this->hook, 1));
    do_action(RunScheduler::EXECUTE_HOOK);
    remove_action(RunScheduler::EXECUTE_HOOK, $during);
    wp_set_current_user((new AgentAccount)->id($this->agent));
    do_action($this->hook, 2);

    expect(queuedRuns($this->agent))->toBeEmpty();
});

it('lets the request go on when an agent is stopped or broken, and binds the others', function (): void {
    global $wpdb;

    $this->agents->add(adi('it-broken-'.$this->agent)->on(Trigger::action($this->hook))->requiresApproval('site/unused'));
    $this->agents->add(adi($this->agent)->on(Trigger::action($this->hook)));
    (new WpdbKillSwitch($wpdb))->stop($this->agent);
    bindTriggers($this);

    do_action($this->hook);

    expect(queuedRuns($this->agent))->toBeEmpty();
    (new WpdbKillSwitch($wpdb))->resume($this->agent);
    do_action($this->hook);
    expect(queuedRuns($this->agent))->toHaveCount(1);
});

it('binds the other agents when the class of one cannot be read', function (): void {
    $this->agents->addClass(UnreadableTriggersAgent::class);
    $this->agents->add(adi($this->agent)->on(Trigger::action($this->hook)));
    $log = tempnam(sys_get_temp_dir(), 'adi');
    $previous = ini_set('error_log', $log);

    bindTriggers($this);
    do_action($this->hook);
    ini_set('error_log', (string) $previous);

    expect(queuedRuns($this->agent))->toHaveCount(1)
        ->and(file_get_contents($log))->toContain('it-unreadable')->not->toContain('secret of the site');
    unlink($log);
});

it('lets the request go on when two agents have the same id', function (): void {
    $this->agents->add(adi($this->agent)->on(Trigger::action($this->hook)));
    $this->agents->add(adi($this->agent));
    $log = tempnam(sys_get_temp_dir(), 'adi');
    $previous = ini_set('error_log', $log);

    bindTriggers($this);
    do_action($this->hook);
    ini_set('error_log', (string) $previous);

    expect(queuedRuns($this->agent))->toBeEmpty()->and(file_get_contents($log))->toContain('DuplicateAgentException');
    unlink($log);
});

it('does not bind an agent to an action that hands over a credential', function (): void {
    $this->agents->add(adi($this->agent)->on(Trigger::action('password_reset')));
    bindTriggers($this);

    do_action('password_reset', get_userdata(1), 'hunter2');

    expect(queuedRuns($this->agent))->toBeEmpty();
});

it('plans a schedule once, queues a run for each occurrence, and clears one no agent asks for', function (): void {
    $this->agents->add(adi($this->agent)->on(Trigger::schedule('daily')));
    bindTriggers($this);
    $triggers = bindTriggers($this);
    $arguments = [$this->agent, 'daily'];

    expect(wp_get_scheduled_event(Triggers::SCHEDULE_HOOK, $arguments)->interval)->toBe(DAY_IN_SECONDS);

    do_action_ref_array(Triggers::SCHEDULE_HOOK, $arguments);
    do_action_ref_array(Triggers::SCHEDULE_HOOK, $arguments);
    expect(queuedRuns($this->agent))->toHaveCount(1);

    wp_clear_scheduled_hook(Triggers::SCHEDULE_HOOK, $arguments);
    wp_schedule_event(time() + 2 * DAY_IN_SECONDS, 'daily', Triggers::SCHEDULE_HOOK, $arguments);
    do_action_ref_array(Triggers::SCHEDULE_HOOK, $arguments);
    expect(queuedRuns($this->agent))->toHaveCount(2);

    wp_schedule_event(time() + 60, 'daily', Triggers::SCHEDULE_HOOK, ['it-gone', 'daily']);
    do_action_ref_array(Triggers::SCHEDULE_HOOK, ['it-gone', 'daily']);
    expect(wp_next_scheduled(Triggers::SCHEDULE_HOOK, ['it-gone', 'daily']))->toBeFalse();

    $triggers->unschedule();
    expect(wp_next_scheduled(Triggers::SCHEDULE_HOOK, $arguments))->toBeFalse();
});

it('queues a run from the command line, for an agent that accepts it', function (): void {
    $this->agents->add(adi($this->agent)->on(Trigger::command('run')));
    $this->agents->add(adi('it-closed-'.$this->agent));
    $command = new RunCommand($this->agents, $this->start);
    $command->register();
    wp_set_current_user(1);

    WP_CLI::$commands['adi run']([$this->agent], ['input' => '{"post":42}']);
    $command([$this->agent]);
    $command(['it-closed-'.$this->agent]);
    $command([$this->agent], ['input' => 'nope']);

    $runs = queuedRuns($this->agent);
    expect($runs)->toHaveCount(2)
        ->and((int) $runs[0]['initiated_by'])->toBe(1)
        ->and(array_column(WP_CLI::$said, 0))->toBe(['success', 'success', 'error', 'error']);
});
