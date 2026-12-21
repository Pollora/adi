<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Exception;

use OutOfBoundsException;

/**
 * Thrown when no agent has the id asked for.
 */
final class AgentNotFoundException extends OutOfBoundsException
{
    /**
     * The id may be misspelt, or its class may not be in a scanned directory.
     */
    public static function withId(string $id): self
    {
        return new self(sprintf('No agent has the id "%s".', $id));
    }
}
