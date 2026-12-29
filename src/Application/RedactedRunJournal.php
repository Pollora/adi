<?php

declare(strict_types=1);

namespace Pollora\Adi\Application;

use Pollora\Adi\Domain\Port\RunJournal;
use Pollora\Adi\Domain\Run\Retention;
use Pollora\Adi\Domain\Run\RunEvent;

/**
 * A journal that keeps no content when the retention asks for it.
 *
 * Put it outside every other journal, so that observers get no content either.
 */
final readonly class RedactedRunJournal implements RunJournal
{
    public function __construct(private RunJournal $journal, private Retention $retention) {}

    /**
     * {@inheritDoc}
     */
    public function record(RunEvent $event): void
    {
        $this->journal->record($this->retention->redacted ? $event->withoutContent() : $event);
    }

    /**
     * {@inheritDoc}
     */
    public function of(string $runId): array
    {
        return $this->journal->of($runId);
    }
}
