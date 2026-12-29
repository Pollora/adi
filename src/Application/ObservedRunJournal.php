<?php

declare(strict_types=1);

namespace Pollora\Adi\Application;

use Pollora\Adi\Domain\Port\Observer;
use Pollora\Adi\Domain\Port\RunJournal;
use Pollora\Adi\Domain\Run\RunEvent;
use Throwable;

/**
 * A journal that tells observers about each fact, once it is stored.
 *
 * Give it to every use case that records, in place of the journal it wraps.
 */
final readonly class ObservedRunJournal implements RunJournal
{
    /** @var list<Observer> */
    private array $observers;

    public function __construct(private RunJournal $journal, Observer ...$observers)
    {
        $this->observers = array_values($observers);
    }

    /**
     * {@inheritDoc}
     */
    public function record(RunEvent $event): void
    {
        $this->journal->record($event);

        foreach ($this->observers as $observer) {
            try {
                $observer->notify($event);
            } catch (Throwable $error) {
                // A run must not fail, or stop between a call and its result, because of who watches it.
                // The message may hold what the run handled: only what and where are logged.
                error_log(sprintf('adi: an observer met %s at %s:%d', $error::class, $error->getFile(), $error->getLine()));
            }
        }
    }

    /**
     * {@inheritDoc}
     */
    public function of(string $runId): array
    {
        return $this->journal->of($runId);
    }
}
