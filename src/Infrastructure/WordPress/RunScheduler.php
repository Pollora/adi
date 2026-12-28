<?php

declare(strict_types=1);

namespace Pollora\Adi\Infrastructure\WordPress;

use Closure;
use Pollora\Adi\Application\ExecuteRun;
use Pollora\Adi\Application\SweepRuns;
use Throwable;

/**
 * Listens for the runs a dispatcher sent, and sweeps every five minutes.
 *
 * The sweep is a WP-Cron event even where Action Scheduler is there, so that a
 * stuck queue does not stop what is meant to unstick runs.
 */
final readonly class RunScheduler
{
    /** Fired in the background with the id of one run. */
    public const string EXECUTE_HOOK = 'pollora/adi/execute_run';

    /** Fired every five minutes. */
    public const string SWEEP_HOOK = 'pollora/adi/sweep_runs';

    private const string SCHEDULE = 'pollora_adi_five_minutes';

    /** Seconds a worker may take before PHP stops it: well past the limit a run sets itself. */
    private const int TIME_LIMIT = 3600;

    /**
     * Both are built only when a background task asks for them, not on every page.
     *
     * @param  Closure(): ExecuteRun  $execute
     * @param  Closure(): SweepRuns  $sweep
     */
    public function __construct(private Closure $execute, private Closure $sweep) {}

    /**
     * Call once when your code boots, in every request.
     */
    public function register(): void
    {
        add_filter('cron_schedules', $this->schedules(...));
        add_action(self::EXECUTE_HOOK, $this->execute(...));
        add_action(self::SWEEP_HOOK, $this->sweep(...));

        if (did_action('init') > 0) {
            $this->plan();
        } else {
            add_action('init', $this->plan(...));
        }
    }

    /**
     * Stop sweeping, such as when your plugin is deactivated.
     */
    public function unschedule(): void
    {
        wp_clear_scheduled_hook(self::SWEEP_HOOK);
    }

    /**
     * @param  array<string, array{interval: int, display: string}>  $schedules
     * @return array<string, array{interval: int, display: string}>
     */
    private function schedules(array $schedules): array
    {
        return $schedules + [self::SCHEDULE => ['interval' => 300, 'display' => 'Every five minutes (adi)']];
    }

    /**
     * Put the sweep on the calendar, if it is not there.
     */
    private function plan(): void
    {
        if (wp_next_scheduled(self::SWEEP_HOOK) === false) {
            wp_schedule_event(time() + 300, self::SCHEDULE, self::SWEEP_HOOK);
        }
    }

    /**
     * Carry one run.
     */
    private function execute(mixed $runId): void
    {
        if (! is_string($runId)) {
            return;
        }

        // Hosts often stop PHP after 30 seconds, in the middle of a run.
        $limit = (int) ini_get('max_execution_time');

        if ($limit > 0 && $limit < self::TIME_LIMIT && function_exists('set_time_limit')) {
            set_time_limit(self::TIME_LIMIT);
        }

        ($this->execute)()->execute($runId);
    }

    /**
     * One sweep.
     */
    private function sweep(): void
    {
        try {
            ($this->sweep)()->sweep();
        } catch (Throwable $error) {
            // WP-Cron catches nothing: letting it out would stop the tasks of others, every five minutes.
            // The message may hold a query or a key: only what and where are logged.
            error_log(sprintf('adi: the sweep met %s at %s:%d', $error::class, $error->getFile(), $error->getLine()));
        }
    }
}
