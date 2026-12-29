<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Port;

use Pollora\Adi\Domain\Change\Change;
use Pollora\Adi\Domain\Change\ChangeStatus;
use Pollora\Adi\Domain\Change\RecordedChange;
use Pollora\Adi\Domain\Exception\RunStoreException;
use Pollora\Adi\Domain\Tool\ToolCall;

/**
 * Keeps what the writes of agents changed.
 */
interface ChangesetStore
{
    /**
     * Write a change down before it is made, as applying.
     *
     * @param  int  $rank  Which of the changes of the call.
     * @param  Change|null  $change  Null when nobody can tell what the call changes: it cannot be undone.
     * @return int Its id.
     *
     * @throws RunStoreException When it could not be written: the change must then not be made.
     */
    public function begin(string $runId, ToolCall $call, int $rank, ?Change $change): int;

    /**
     * Say how it went.
     *
     * @param  string|null  $objectId  The object, once it exists.
     * @param  array<array-key, mixed>|null  $after  The state read back; null when the object is not there.
     *
     * @throws RunStoreException
     */
    public function complete(int $id, ChangeStatus $status, ?string $objectId, ?array $after): void;

    /**
     * The changes of a run, in the order they were made.
     *
     * @return list<RecordedChange>
     */
    public function of(string $runId): array;
}
