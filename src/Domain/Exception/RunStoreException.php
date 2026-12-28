<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Exception;

use RuntimeException;

/**
 * Thrown when runs cannot be read or written. A run whose state cannot be kept does not go on.
 */
final class RunStoreException extends RuntimeException
{
    /**
     * With what the database said.
     */
    public static function writeFailed(string $reason): self
    {
        return new self(sprintf('The run could not be written: %s', $reason));
    }

    /**
     * With what the database said.
     */
    public static function readFailed(string $reason): self
    {
        return new self(sprintf('The run could not be read: %s', $reason));
    }

    /**
     * The tables are not there after they were asked for.
     */
    public static function missingTable(string $table): self
    {
        return new self(sprintf('The run table "%s" could not be created.', $table));
    }
}
