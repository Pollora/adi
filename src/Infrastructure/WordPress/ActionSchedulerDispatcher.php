<?php

declare(strict_types=1);

namespace Pollora\Adi\Infrastructure\WordPress;

use ActionScheduler;
use Pollora\Adi\Domain\Exception\DispatchException;
use Pollora\Adi\Domain\Port\Dispatcher;

/**
 * Sends a run to Action Scheduler, which WooCommerce and many plugins bring.
 *
 * Its queue is shared by the whole site and a run is long: runs take a lower
 * priority, so that the actions of others are claimed first.
 */
final class ActionSchedulerDispatcher implements Dispatcher
{
    private const string GROUP = 'pollora-adi';

    /** Above the default of 10: claimed after it. */
    private const int PRIORITY = 20;

    /**
     * Whether Action Scheduler is loaded and ready to take actions.
     */
    public static function available(): bool
    {
        // An old copy, brought by some plugin, may lack the newer function.
        return class_exists(ActionScheduler::class)
            && function_exists('as_has_scheduled_action')
            && ActionScheduler::is_initialized();
    }

    /**
     * {@inheritDoc}
     */
    public function dispatch(string $runId): void
    {
        // Not the unique flag of Action Scheduler: in older copies it ignores the arguments.
        if (as_has_scheduled_action(RunScheduler::EXECUTE_HOOK, [$runId], self::GROUP)) {
            return;
        }

        if (as_enqueue_async_action(RunScheduler::EXECUTE_HOOK, [$runId], self::GROUP, false, self::PRIORITY) === 0) {
            throw DispatchException::refused($runId, 'Action Scheduler did not keep the action.');
        }
    }
}
