<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Exception;

use RuntimeException;

/**
 * Thrown when the user agents act as cannot be created. No tool runs without it.
 */
final class AgentAccountException extends RuntimeException
{
    /**
     * With the reason WordPress gave.
     */
    public static function notCreated(string $reason): self
    {
        return new self(sprintf('The agent user could not be created: %s', $reason));
    }
}
