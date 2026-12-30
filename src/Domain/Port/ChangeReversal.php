<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Port;

use Pollora\Adi\Domain\Change\RecordedChange;
use Pollora\Adi\Domain\Run\Run;

/**
 * Reads what a change touched, and writes its earlier values back, as the agent of
 * the run. Nothing here asks who may undo: the caller does.
 */
interface ChangeReversal
{
    /**
     * Whether the ability that made the change can still put it back.
     */
    public function restorable(RecordedChange $change): bool;

    /**
     * The given fields of the object as they are now, as they would read once stored;
     * null when it is gone.
     *
     * @param  list<array-key>  $fields
     * @return array<array-key, mixed>|null
     */
    public function current(Run $run, RecordedChange $change, array $fields): ?array;

    /**
     * Write the earlier values back, or remove what the change created.
     *
     * @return string|null Why it could not be done, in words for the person who asked.
     */
    public function restore(Run $run, RecordedChange $change): ?string;
}
