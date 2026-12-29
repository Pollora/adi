<?php

declare(strict_types=1);

use Pollora\Adi\AgentRegistry;
use Pollora\Adi\Application\ExecuteRun;
use Pollora\Adi\Application\PurgeRuns;
use Pollora\Adi\Application\SettleRun;
use Pollora\Adi\Application\SweepRuns;
use Pollora\Adi\Domain\Agent\Trigger;
use Pollora\Adi\Domain\Run\IdempotencyKey;
use Pollora\Adi\Domain\Run\Run;
use Pollora\Adi\Domain\Run\RunStatus;
use Pollora\Adi\Infrastructure\Pricing\ConfiguredPricingSource;
use Pollora\Adi\Infrastructure\Routing\ConfiguredModelRouter;
use Pollora\Adi\Infrastructure\WordPress\AbilityToolGateway;
use Pollora\Adi\Infrastructure\WordPress\AiClientModelGateway;
use Pollora\Adi\Infrastructure\WordPress\LedgerSchema;
use Pollora\Adi\Infrastructure\WordPress\RunScheduler;
use Pollora\Adi\Infrastructure\WordPress\RunSchema;
use Pollora\Adi\Infrastructure\WordPress\WordPressDispatcher;
use Pollora\Adi\Infrastructure\WordPress\WpdbApprovalStore;
use Pollora\Adi\Infrastructure\WordPress\WpdbBudgetLedger;
use Pollora\Adi\Infrastructure\WordPress\WpdbConversationStore;
use Pollora\Adi\Infrastructure\WordPress\WpdbKillSwitch;
use Pollora\Adi\Infrastructure\WordPress\WpdbRunContent;
use Pollora\Adi\Infrastructure\WordPress\WpdbRunJournal;
use Pollora\Adi\Infrastructure\WordPress\WpdbRunStore;

/*
 * The order of the tests matters: Action Scheduler cannot be unloaded once loaded,
 * so what WP-Cron does without it comes first.
 */

/**
 * A queued run of an agent nobody declares: carrying it fails it, which shows it was carried.
 */
function orphanRun(DateTimeImmutable $at): Run
{
    global $wpdb;

    $id = wp_generate_uuid4();
    $run = Run::queue($id, 'gone', Trigger::manual(), IdempotencyKey::for('gone', Trigger::manual(), occurrence: $id), $at);
    (new WpdbRunStore($wpdb))->add($run);

    return $run;
}

function statusOf(Run $run): ?RunStatus
{
    global $wpdb;

    return (new WpdbRunStore($wpdb))->find($run->id)?->status;
}

beforeEach(function (): void {
    global $wpdb;

    (new RunSchema($wpdb))->install();
    (new LedgerSchema($wpdb))->install();
    // The sweep reads the oldest runs first: those other tests left must not crowd these out.
    $wpdb->query($wpdb->prepare('TRUNCATE TABLE %i', (new RunSchema($wpdb))->runs()));

    $agents = new AgentRegistry;
    $this->scheduler = new RunScheduler(
        static fn (): ExecuteRun => new ExecuteRun(
            $agents,
            new WpdbRunStore($wpdb),
            new WpdbRunJournal($wpdb),
            new WpdbConversationStore($wpdb),
            new ConfiguredModelRouter([]),
            new AiClientModelGateway,
            new AbilityToolGateway($agents),
            new WpdbBudgetLedger($wpdb),
            new ConfiguredPricingSource([]),
            new WpdbKillSwitch($wpdb),
            new WpdbApprovalStore($wpdb),
        ),
        static fn (): SweepRuns => new SweepRuns($agents, new WpdbRunStore($wpdb), new WpdbRunJournal($wpdb), new WordPressDispatcher, new SettleRun(new WpdbRunStore($wpdb), new WpdbRunJournal($wpdb), new WpdbApprovalStore($wpdb), new WordPressDispatcher)),
        static fn (): PurgeRuns => new PurgeRuns(new WpdbRunContent($wpdb)),
    );
    $this->scheduler->register();
});

afterEach(function (): void {
    remove_all_actions(RunScheduler::EXECUTE_HOOK);
    remove_all_actions(RunScheduler::SWEEP_HOOK);
    remove_all_actions(RunScheduler::PURGE_HOOK);
    wp_unschedule_hook(RunScheduler::EXECUTE_HOOK);
    $this->scheduler->unschedule();
});

it('plans the sweep every five minutes, once', function (): void {
    $this->scheduler->register();

    $event = wp_get_scheduled_event(RunScheduler::SWEEP_HOOK);

    expect($event)->not->toBeFalse()
        ->and($event->interval)->toBe(300);
});

it('plans the purge once, erases when its event fires, and clears it', function (): void {
    global $wpdb;

    $this->scheduler->register();
    $monthsAgo = new DateTimeImmutable('-60 days');
    $old = orphanRun($monthsAgo);
    $runs = new WpdbRunStore($wpdb);
    $runs->update($old->become(RunStatus::Cancelled, $monthsAgo, 'Why.'));

    expect(wp_get_scheduled_event(RunScheduler::PURGE_HOOK)->interval)->toBe(300);

    do_action(RunScheduler::PURGE_HOOK);

    expect($runs->find($old->id)->reason)->toBeNull();

    $this->scheduler->unschedule();

    expect(wp_next_scheduled(RunScheduler::PURGE_HOOK))->toBeFalse();
});

it('sends each run to WP-Cron once, and carries it when the event fires', function (): void {
    [$first, $second] = [orphanRun(new DateTimeImmutable), orphanRun(new DateTimeImmutable)];
    $dispatcher = new WordPressDispatcher;
    $dispatcher->dispatch($first->id);
    $dispatcher->dispatch($first->id);
    $dispatcher->dispatch($second->id);
    $events = array_merge(...array_values(array_map(
        static fn (array $hooks): array => array_values($hooks[RunScheduler::EXECUTE_HOOK] ?? []),
        _get_cron_array(),
    )));

    expect(array_column($events, 'args'))->toEqualCanonicalizing([[$first->id], [$second->id]]);

    do_action_ref_array(RunScheduler::EXECUTE_HOOK, [$first->id]);

    expect(statusOf($first))->toBe(RunStatus::Failed)
        ->and(statusOf($second))->toBe(RunStatus::Queued);
});

it('sweeps what was left behind when its event fires', function (): void {
    global $wpdb;

    $hourAgo = new DateTimeImmutable('-1 hour');
    $lost = orphanRun($hourAgo);
    $abandoned = orphanRun($hourAgo);
    $runs = new WpdbRunStore($wpdb);
    $runs->update($abandoned->become(RunStatus::Running, $hourAgo));

    do_action(RunScheduler::SWEEP_HOOK);

    expect(statusOf($abandoned))->toBe(RunStatus::Failed)
        ->and(wp_next_scheduled(RunScheduler::EXECUTE_HOOK, [$lost->id]))->not->toBeFalse()
        ->and(statusOf($lost))->toBe(RunStatus::Queued);
});

it('does not let a run it cannot read stop the sweep, or WP-Cron', function (): void {
    global $wpdb;

    $hourAgo = new DateTimeImmutable('-1 hour');
    $broken = orphanRun($hourAgo);
    $wpdb->update((new RunSchema($wpdb))->runs(), ['inputs' => '{'], ['id' => $broken->id]);
    $abandoned = orphanRun($hourAgo);
    (new WpdbRunStore($wpdb))->update($abandoned->become(RunStatus::Running, $hourAgo));
    $log = (string) ini_set('error_log', '/dev/null');

    try {
        do_action(RunScheduler::SWEEP_HOOK);
    } finally {
        ini_set('error_log', $log);
    }

    expect(statusOf($abandoned))->toBe(RunStatus::Failed);
});

it('prefers Action Scheduler once it is ready, and carries the run through it', function (): void {
    require_once dirname(__DIR__, 2).'/vendor/woocommerce/action-scheduler/action-scheduler.php';

    [$first, $second] = [orphanRun(new DateTimeImmutable), orphanRun(new DateTimeImmutable)];
    $dispatcher = new WordPressDispatcher;
    $dispatcher->dispatch($first->id);
    $dispatcher->dispatch($first->id);
    $dispatcher->dispatch($second->id);
    $pending = static fn (): array => array_values(array_map(
        static fn ($action): array => $action->get_args(),
        as_get_scheduled_actions(['hook' => RunScheduler::EXECUTE_HOOK, 'status' => 'pending', 'per_page' => 50]),
    ));

    expect($pending())->toEqualCanonicalizing([[$first->id], [$second->id]])
        ->and(wp_next_scheduled(RunScheduler::EXECUTE_HOOK, [$first->id]))->toBeFalse();

    ActionScheduler::runner()->run();

    expect(statusOf($first))->toBe(RunStatus::Failed)
        ->and(statusOf($second))->toBe(RunStatus::Failed)
        ->and($pending())->toBe([]);
});
