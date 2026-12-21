<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Exception;

use InvalidArgumentException;
use JsonException;

/**
 * Thrown when a run cannot be identified from what it was given.
 */
final class InvalidRunInputException extends InvalidArgumentException
{
    /**
     * Inputs are hashed as JSON, which rules out resources, invalid UTF-8 and the like.
     */
    public static function notSerialisable(string $agentId, JsonException $previous): self
    {
        return new self(sprintf('The inputs given to agent "%s" cannot be written as JSON: %s.', $agentId, $previous->getMessage()), previous: $previous);
    }

    /**
     * The stored value is not a SHA-256 hash, so it was not written by adi.
     */
    public static function malformedKey(string $value): self
    {
        return new self(sprintf('"%s" is not an idempotency key.', $value));
    }
}
