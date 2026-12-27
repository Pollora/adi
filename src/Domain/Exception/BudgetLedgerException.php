<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Exception;

use RuntimeException;

/**
 * Thrown when the ledger cannot be read or written. No model is called on money that could not be set aside.
 */
final class BudgetLedgerException extends RuntimeException
{
    /**
     * With what the database said.
     */
    public static function writeFailed(string $reason): self
    {
        return new self(sprintf('The budget ledger could not be written: %s', $reason));
    }
}
