<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Exception;

use RuntimeException;

/**
 * A run was asked of an agent the kill switch stops. Nothing was stored: the same
 * work may be asked again once the agent is resumed.
 */
final class AgentStoppedException extends RuntimeException
{
    public static function named(string $agentId): self
    {
        return new self(sprintf('Agent "%s" is stopped.', $agentId));
    }
}
