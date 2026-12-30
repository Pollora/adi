<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Port;

/**
 * Counts what waits for a person, without showing it.
 */
interface ApprovalCounter
{
    /** The requests somebody can decide now. */
    public function pendingCount(): int;
}
