<?php

declare(strict_types=1);

namespace Pollora\Adi\Application;

use Closure;
use DateTimeImmutable;
use Pollora\Adi\Domain\Approval\Approval;
use Pollora\Adi\Domain\Exception\ApprovalException;
use Pollora\Adi\Domain\Port\ApprovalStore;
use Pollora\Adi\Domain\Port\Reviewers;
use Pollora\Adi\Domain\Port\RunJournal;
use Pollora\Adi\Domain\Port\RunStore;
use Pollora\Adi\Domain\Run\RunEvent;
use Pollora\Adi\Domain\Run\RunEventType;
use Pollora\Adi\Domain\Run\RunStatus;

/**
 * A person approves or refuses one call.
 *
 * Whether this person may decide is checked by the caller, as for the kill
 * switch: give the id of the user who is asking, never one they sent.
 */
final readonly class DecideApproval
{
    /** @var Closure(): DateTimeImmutable */
    private Closure $now;

    /**
     * @param  (Closure(): DateTimeImmutable)|null  $now  The clock.
     */
    public function __construct(
        private RunStore $runs,
        private RunJournal $journal,
        private ApprovalStore $approvals,
        private Reviewers $reviewers,
        private SettleRun $settlement,
        ?Closure $now = null,
    ) {
        $this->now = $now ?? static fn (): DateTimeImmutable => new DateTimeImmutable;
    }

    /**
     * Approve one call. The run carries on once every call it waits for is approved.
     *
     * The person is recorded as the editorial owner of the change.
     *
     * @throws ApprovalException
     */
    public function approve(string $approvalId, int $userId, string $comment = ''): void
    {
        $this->decide($approvalId, true, $userId, $comment);
    }

    /**
     * Refuse one call: the run is cancelled, and none of the calls it waits for is made.
     *
     * @throws ApprovalException
     */
    public function refuse(string $approvalId, int $userId, string $comment = ''): void
    {
        $this->decide($approvalId, false, $userId, $comment);
    }

    /**
     * @throws ApprovalException
     */
    private function decide(string $approvalId, bool $approved, int $userId, string $comment): void
    {
        $approval = $this->approvals->find($approvalId);

        if (! $approval instanceof Approval) {
            throw ApprovalException::unknown($approvalId);
        }

        if (! $this->reviewers->isPerson($userId)) {
            throw ApprovalException::notAPerson($userId);
        }

        if ($this->runs->find($approval->runId)?->status !== RunStatus::AwaitingApproval) {
            throw ApprovalException::runNotWaiting($approval->runId);
        }

        if (! $this->approvals->decide($approvalId, $approved, $userId, ($this->now)(), $comment, $approved ? $userId : null)) {
            throw ApprovalException::alreadyDecided($approvalId);
        }

        $this->journal->record(new RunEvent($approval->runId, RunEventType::ApprovalDecided, ($this->now)(), [
            'approval' => $approval->id,
            'position' => $approval->position,
            'index' => $approval->index,
            'ability' => $approval->ability,
            'approved' => $approved,
            'by' => $userId,
        ]));

        $this->settlement->settle($approval->runId);
    }
}
