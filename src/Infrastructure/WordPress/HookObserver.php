<?php

declare(strict_types=1);

namespace Pollora\Adi\Infrastructure\WordPress;

use Pollora\Adi\Domain\Port\Observer;
use Pollora\Adi\Domain\Run\RunEvent;

/**
 * Publishes each fact of a run as a WordPress action, `pollora/adi/<type>`, such as
 * `pollora/adi/tool_called`, with the RunEvent as its only argument.
 *
 * A listener gets what the journal keeps, and runs inside the worker that carries
 * the run: it should be quick. ObservedRunJournal keeps its errors out of the run.
 */
final class HookObserver implements Observer
{
    /** Followed by the type of the event. */
    public const string PREFIX = 'pollora/adi/';

    /**
     * {@inheritDoc}
     */
    public function notify(RunEvent $event): void
    {
        do_action(self::PREFIX.$event->type->value, $event);
    }
}
