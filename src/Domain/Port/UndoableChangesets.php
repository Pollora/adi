<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Port;

use Closure;
use Pollora\Adi\Domain\Exception\ChangesetException;
use Pollora\Adi\Domain\Exception\RunStoreException;

/**
 * Changesets whose writes can be taken back.
 */
interface UndoableChangesets extends PendingChangesets
{
    /**
     * Do some work on the changesets of a run while no other process does: applying and
     * undoing a run both write, and each reads what the other changes. A process that
     * dies lets go.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     *
     * @throws ChangesetException When another process is at it.
     * @throws RunStoreException
     */
    public function exclusively(string $runId, Closure $work): mixed;

    /**
     * Write down that a change is about to be taken back.
     *
     * @throws RunStoreException When it could not be written: it must then not be taken back.
     */
    public function undoing(int $id): void;

    /**
     * @throws RunStoreException
     */
    public function undone(int $id): void;
}
