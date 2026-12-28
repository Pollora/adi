<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Exception;

use RuntimeException;

/**
 * The kill switch cannot be read or written. Nothing may be assumed about it.
 */
final class KillSwitchException extends RuntimeException
{
    public static function readFailed(string $error): self
    {
        return new self(sprintf('The kill switch cannot be read: %s', $error));
    }

    public static function writeFailed(string $error): self
    {
        return new self(sprintf('The kill switch cannot be changed: %s', $error));
    }
}
