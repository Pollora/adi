<?php

declare(strict_types=1);

namespace Pollora\Adi\Infrastructure\WordPress;

use Pollora\Adi\Domain\Exception\DispatchException;
use Pollora\Adi\Domain\Port\Dispatcher;
use WP_Error;

/**
 * Sends a run to WP-Cron.
 */
final class WpCronDispatcher implements Dispatcher
{
    /**
     * {@inheritDoc}
     */
    public function dispatch(string $runId): void
    {
        if (wp_next_scheduled(RunScheduler::EXECUTE_HOOK, [$runId]) !== false) {
            return;
        }

        $scheduled = wp_schedule_single_event(time(), RunScheduler::EXECUTE_HOOK, [$runId], true);

        // Core refuses the same event twice: the run is already waiting.
        if ($scheduled instanceof WP_Error && $scheduled->get_error_code() !== 'duplicate_event') {
            throw DispatchException::refused($runId, $scheduled->get_error_message());
        }

        if ($scheduled === false) {
            throw DispatchException::refused($runId, 'WP-Cron did not keep the event.');
        }
    }
}
