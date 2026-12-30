<?php

declare(strict_types=1);

namespace Pollora\Adi\Application;

use Closure;
use DateTimeImmutable;
use Pollora\Adi\Domain\Approval\Approval;
use Pollora\Adi\Domain\Approval\FourEyes;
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
 * Give the id of the user who is asking, never one they sent: it is that user
 * whose right to decide is checked.
 */
final readonly class DecideApproval
{
    /** @var Closure(): DateTimeImmutable */
    private Closure $now;

    /**
     * @param  (Closure(): DateTimeImmutable)|null  $now  The clock.
     * @param  bool  $fourEyes  Whoever asked for a run cannot approve its calls; refusing them stays open.
     */
    public function __construct(
        private RunStore $runs,
        private RunJournal $journal,
        private ApprovalStore $approvals,
        private Reviewers $reviewers,
        private SettleRun $settlement,
        ?Closure $now = null,
        private bool $fourEyes = false,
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
        if (! $this->reviewers->isPerson($userId)) {
            throw ApprovalException::notAPerson($userId);
        }

        // Before looking the request up: who may not decide learns nothing about it.
        if (! $this->reviewers->mayApprove($userId)) {
            throw ApprovalException::notAllowed($userId);
        }

        $approval = $this->approvals->find($approvalId);

        if (! $approval instanceof Approval) {
            throw ApprovalException::unknown($approvalId);
        }

        $run = $this->runs->find($approval->runId);

        if ($run?->status !== RunStatus::AwaitingApproval) {
            throw ApprovalException::runNotWaiting($approval->runId);
        }

        if ($approved && FourEyes::forbids($this->fourEyes, $run, $userId)) {
            throw ApprovalException::ownRequest($userId);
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
