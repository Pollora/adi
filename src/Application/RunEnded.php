<?php

declare(strict_types=1);

namespace Pollora\Adi\Application;

use Pollora\Adi\Domain\Run\RunStatus;
use RuntimeException;

/**
 * Leaves the run loop, with how the run ends. It does not leave the application layer.
 *
 * @internal
 */
final class RunEnded extends RuntimeException
{
    private function __construct(public readonly RunStatus $status, string $reason)
    {
        parent::__construct($reason);
    }

    public static function failed(string $reason): self
    {
        return new self(RunStatus::Failed, $reason);
    }

    public static function overBudget(string $reason): self
    {
        return new self(RunStatus::BudgetExceeded, $reason);
    }

    public static function timedOut(): self
    {
        return new self(RunStatus::TimedOut, 'The run reached its limit of time.');
    }

    public static function stopped(): self
    {
        return new self(RunStatus::Cancelled, 'Stopped by the kill switch.');
    }

    /**
     * Someone else decided: the status they gave stays.
     */
    public static function byAnother(): self
    {
        return new self(RunStatus::Cancelled, '');
    }
}
