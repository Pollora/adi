<?php

declare(strict_types=1);

namespace Pollora\Adi\Testing;

use Pollora\Adi\Domain\Port\RunJournal;
use Pollora\Adi\Domain\Run\RunEvent;

/**
 * The facts of runs, kept for the length of a test.
 */
final class InMemoryRunJournal implements RunJournal
{
    /** @var list<RunEvent> */
    private array $events = [];

    public function record(RunEvent $event): void
    {
        $this->events[] = $event;
    }

    public function of(string $runId): array
    {
        return array_values(array_filter($this->events, static fn (RunEvent $event): bool => $event->runId === $runId));
    }
}
