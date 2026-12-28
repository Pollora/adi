<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Port;

use Pollora\Adi\Domain\Run\RunEvent;

/**
 * Keeps the facts of each run.
 *
 * Unlike an Observer, a journal is relied on: what a run already did is read
 * back from it, so a fact it cannot keep is an error.
 */
interface RunJournal
{
    /**
     * Add a fact. It is stored once this returns.
     */
    public function record(RunEvent $event): void;

    /**
     * The facts of a run, in the order they were recorded.
     *
     * @return list<RunEvent>
     */
    public function of(string $runId): array;
}
