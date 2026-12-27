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

    /**
     * With what the database said.
     */
    public static function readFailed(string $reason): self
    {
        return new self(sprintf('The budget ledger could not be read: %s', $reason));
    }

    /**
     * A cost was reported for money the ledger never set aside.
     */
    public static function unknownReservation(string $id): self
    {
        return new self(sprintf('The budget ledger holds no reservation "%s".', $id));
    }

    /**
     * The tables are not there after they were asked for.
     */
    public static function missingTable(string $table): self
    {
        return new self(sprintf('The budget ledger table "%s" could not be created.', $table));
    }
}
