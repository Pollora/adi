<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Exception;

use InvalidArgumentException;

/**
 * Thrown on a routing configuration that does not mean what it says.
 */
final class InvalidRoutingException extends InvalidArgumentException
{
    /**
     * A tier or a sensitivity that does not exist: a typo would otherwise open every provider.
     */
    public static function unknownKey(string $kind, string $key): self
    {
        return new self(sprintf('The routing configuration names an unknown %s "%s".', $kind, $key));
    }

    /**
     * A model not written as `provider/model`.
     */
    public static function malformedModel(string $name): self
    {
        return new self(sprintf('The routing configuration names "%s": write a model as provider/model.', $name));
    }
}
