<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Run;

/**
 * Where a run stands, and where it may go next.
 */
enum RunStatus: string
{
    case Queued = 'queued';
    case Running = 'running';
    case AwaitingApproval = 'awaiting_approval';
    case Completed = 'completed';
    case Failed = 'failed';
    case Cancelled = 'cancelled';
    case BudgetExceeded = 'budget_exceeded';
    case TimedOut = 'timed_out';

    /**
     * @return list<self>
     */
    public function next(): array
    {
        return match ($this) {
            // A run can wait for approval before it starts, when its estimated cost is above the threshold.
            self::Queued => [self::Running, self::AwaitingApproval, self::Failed, self::Cancelled, self::BudgetExceeded],
            self::Running => [self::AwaitingApproval, self::Completed, self::Failed, self::Cancelled, self::BudgetExceeded, self::TimedOut],
            // A refusal cancels the run; a request nobody answers times out.
            self::AwaitingApproval => [self::Running, self::Cancelled, self::TimedOut],
            self::Completed, self::Failed, self::Cancelled, self::BudgetExceeded, self::TimedOut => [],
        };
    }

    /**
     * Whether a run may go from this status to the given one.
     */
    public function canBecome(self $status): bool
    {
        return in_array($status, $this->next(), true);
    }

    /**
     * Whether the run is over and nothing can follow.
     */
    public function isFinal(): bool
    {
        return $this->next() === [];
    }
}
