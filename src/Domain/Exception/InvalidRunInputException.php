<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Exception;

use InvalidArgumentException;
use JsonException;

final class InvalidRunInputException extends InvalidArgumentException
{
    public static function notSerialisable(string $agentId, JsonException $previous): self
    {
        return new self(sprintf('The inputs given to agent "%s" cannot be written as JSON: %s.', $agentId, $previous->getMessage()), previous: $previous);
    }

    public static function malformedKey(string $value): self
    {
        return new self(sprintf('"%s" is not an idempotency key.', $value));
    }
}
