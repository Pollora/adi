<?php

declare(strict_types=1);

namespace Pollora\Adi\Infrastructure\WordPress;

use Closure;
use Pollora\Adi\Application\ExecuteRun;
use Pollora\Adi\Application\PurgeRuns;
use Pollora\Adi\Application\SweepRuns;
use Throwable;

/**
 * Listens for the runs a dispatcher sent, sweeps and purges every five minutes.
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

    /** Fired every five minutes: erases what runs are no longer meant to keep. */
    public const string PURGE_HOOK = 'pollora/adi/purge_runs';

    private const string SCHEDULE = 'pollora_adi_five_minutes';

    /** Seconds a worker may take before PHP stops it: well past the limit a run sets itself. */
    private const int TIME_LIMIT = 3600;

    /**
     * Each is built only when a background task asks for it, not on every page.
     *
     * @param  Closure(): ExecuteRun  $execute
     * @param  Closure(): SweepRuns  $sweep
     * @param  Closure(): PurgeRuns  $purge
     */
    public function __construct(private Closure $execute, private Closure $sweep, private Closure $purge) {}

    /**
     * Call once when your code boots, in every request.
     */
    public function register(): void
    {
        add_filter('cron_schedules', $this->schedules(...));
        add_action(self::EXECUTE_HOOK, $this->execute(...));
        add_action(self::SWEEP_HOOK, $this->sweep(...));
        add_action(self::PURGE_HOOK, $this->purge(...));

        if (did_action('init') > 0) {
            $this->plan();
        } else {
            add_action('init', $this->plan(...));
        }
    }

    /**
     * Stop sweeping and purging, such as when your plugin is deactivated.
     */
    public function unschedule(): void
    {
        wp_clear_scheduled_hook(self::SWEEP_HOOK);
        wp_clear_scheduled_hook(self::PURGE_HOOK);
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
     * Put the sweep and the purge on the calendar, if they are not there.
     */
    private function plan(): void
    {
        foreach ([self::SWEEP_HOOK, self::PURGE_HOOK] as $hook) {
            if (wp_next_scheduled($hook) === false) {
                wp_schedule_event(time() + 300, self::SCHEDULE, $hook);
            }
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
        $this->contained('sweep', fn () => ($this->sweep)()->sweep());
    }

    /**
     * One purge.
     */
    private function purge(): void
    {
        $this->contained('purge', fn () => ($this->purge)()->purge());
    }

    /**
     * Run a task of the calendar without letting it fail the others.
     *
     * @param  Closure(): void  $task
     */
    private function contained(string $name, Closure $task): void
    {
        try {
            $task();
        } catch (Throwable $error) {
            // WP-Cron catches nothing: letting it out would stop the tasks of others, every five minutes.
            // The message may hold a query or a key: only what and where are logged.
            error_log(sprintf('adi: the %s met %s at %s:%d', $name, $error::class, $error->getFile(), $error->getLine()));
        }
    }
}
