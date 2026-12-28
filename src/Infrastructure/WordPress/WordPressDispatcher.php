<?php

declare(strict_types=1);

namespace Pollora\Adi\Infrastructure\WordPress;

use Pollora\Adi\Domain\Port\Dispatcher;

/**
 * Action Scheduler when it is ready, WP-Cron otherwise. Chosen at each dispatch,
 * since a plugin may load Action Scheduler after adi is set up.
 */
final class WordPressDispatcher implements Dispatcher
{
    /**
     * {@inheritDoc}
     */
    public function dispatch(string $runId): void
    {
        (ActionSchedulerDispatcher::available() ? new ActionSchedulerDispatcher : new WpCronDispatcher)->dispatch($runId);
    }
}
