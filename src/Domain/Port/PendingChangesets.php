<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Port;

use Pollora\Adi\Domain\Change\Change;
use Pollora\Adi\Domain\Exception\RunStoreException;
use Pollora\Adi\Domain\Tool\ToolCall;

/**
 * Changesets that also keep what dry runs propose.
 */
interface PendingChangesets extends ChangesetStore
{
    /**
     * Write down a change nothing made, as pending.
     *
     * @param  int  $rank  Which of the changes of the call.
     * @return int Its id.
     *
     * @throws RunStoreException
     */
    public function propose(string $runId, ToolCall $call, int $rank, Change $change): int;

    /**
     * Erase pending changes and set them aside for good: they can no longer be applied.
     *
     * @param  list<int>  $ids  Those no longer pending are left as they are.
     *
     * @throws RunStoreException
     */
    public function discard(array $ids): void;

    /**
     * Take pending changes to apply them, as applying: all of them or none, and only once.
     *
     * @param  non-empty-list<int>  $ids
     *
     * @throws RunStoreException
     */
    public function claim(array $ids): bool;
}
