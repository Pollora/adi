<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Exception;

use RuntimeException;

/**
 * Thrown by a step of a mission when the results before it cannot be worked from. The
 * mission stops and shows the message: put no secret and no content in it.
 */
final class InvalidStepResultException extends RuntimeException
{
    public static function because(string $reason): self
    {
        return new self($reason);
    }
}
