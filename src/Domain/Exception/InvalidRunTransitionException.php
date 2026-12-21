<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Exception;

use DomainException;
use Pollora\Adi\Domain\Run\RunStatus;

final class InvalidRunTransitionException extends DomainException
{
    public static function between(string $runId, RunStatus $from, RunStatus $to): self
    {
        return new self(sprintf('Run "%s" cannot go from "%s" to "%s".', $runId, $from->value, $to->value));
    }

    public static function stepOutsideRunning(string $runId, RunStatus $status): self
    {
        return new self(sprintf('Run "%s" cannot take a step while it is "%s".', $runId, $status->value));
    }
}
