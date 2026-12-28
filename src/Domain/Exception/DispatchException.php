<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Exception;

use RuntimeException;

/**
 * Thrown when a run could not be sent to the background. It stays stored and queued.
 */
final class DispatchException extends RuntimeException
{
    /**
     * With what the scheduler said.
     */
    public static function refused(string $runId, string $reason): self
    {
        return new self(sprintf('The run "%s" could not be sent to the background: %s', $runId, $reason));
    }
}
