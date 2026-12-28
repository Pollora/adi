<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Exception;

use DomainException;
use Pollora\Adi\Domain\Run\RunStatus;

/**
 * Thrown when a run is asked to do something its status does not allow.
 */
final class InvalidRunTransitionException extends DomainException
{
    /**
     * The status asked for cannot follow the current one.
     */
    public static function between(string $runId, RunStatus $from, RunStatus $to): self
    {
        return new self(sprintf('Run "%s" cannot go from "%s" to "%s".', $runId, $from->value, $to->value));
    }

    /**
     * Only a queued run is sent to a worker again.
     */
    public static function resendOutsideQueued(string $runId, RunStatus $status): self
    {
        return new self(sprintf('Run "%s" cannot be sent again while it is "%s".', $runId, $status->value));
    }

    /**
     * Only a running run may call a model.
     */
    public static function stepOutsideRunning(string $runId, RunStatus $status): self
    {
        return new self(sprintf('Run "%s" cannot take a step while it is "%s".', $runId, $status->value));
    }
}
