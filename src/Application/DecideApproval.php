<?php

declare(strict_types=1);

namespace Pollora\Adi\Application;

use Closure;
use DateTimeImmutable;
use Pollora\Adi\Domain\Approval\Approval;
use Pollora\Adi\Domain\Approval\FourEyes;
use Pollora\Adi\Domain\Change\Change;
use Pollora\Adi\Domain\Exception\ApprovalException;
use Pollora\Adi\Domain\Port\ApprovalStore;
use Pollora\Adi\Domain\Port\CallReview;
use Pollora\Adi\Domain\Port\Reviewers;
use Pollora\Adi\Domain\Port\RunJournal;
use Pollora\Adi\Domain\Port\RunStore;
use Pollora\Adi\Domain\Run\Run;
use Pollora\Adi\Domain\Run\RunEvent;
use Pollora\Adi\Domain\Run\RunEventType;
use Pollora\Adi\Domain\Run\RunStatus;
use Pollora\Adi\Domain\Tool\ToolCall;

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
        private ?CallReview $review = null,
    ) {
        $this->now = $now ?? static fn (): DateTimeImmutable => new DateTimeImmutable;
    }

    /**
     * Approve one call. The run carries on once every call it waits for is approved.
     *
     * The person is recorded as the editorial owner of the change.
     *
     * With `$arguments`, the person approves the call with these in place of those the
     * agent asked: they are checked first, and count as that person's approval.
     *
     * @param  array<array-key, mixed>|null  $arguments
     *
     * @throws ApprovalException
     */
    public function approve(string $approvalId, int $userId, string $comment = '', ?array $arguments = null): void
    {
        $this->decide($approvalId, true, $userId, $comment, $arguments);
    }

    /**
     * Refuse one call: the run is cancelled, and none of the calls it waits for is made.
     *
     * @throws ApprovalException
     */
    public function refuse(string $approvalId, int $userId, string $comment = ''): void
    {
        $this->decide($approvalId, false, $userId, $comment, null);
    }

    /**
     * @param  array<array-key, mixed>|null  $arguments
     *
     * @throws ApprovalException
     */
    private function decide(string $approvalId, bool $approved, int $userId, string $comment, ?array $arguments): void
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

        $edited = $arguments === null || Change::fingerprint($arguments) === Change::fingerprint($approval->arguments) ? null : $arguments;

        if ($edited !== null) {
            $this->check($approval, $run, $userId, $edited);
        }

        if (! $this->approvals->decide($approvalId, $approved, $userId, ($this->now)(), $comment, $approved ? $userId : null, $edited)) {
            throw ApprovalException::alreadyDecided($approvalId);
        }

        $this->journal->record(new RunEvent($approval->runId, RunEventType::ApprovalDecided, ($this->now)(), [
            'approval' => $approval->id,
            'position' => $approval->position,
            'index' => $approval->index,
            'ability' => $approval->ability,
            'approved' => $approved,
            'by' => $userId,
        ] + ($edited === null ? [] : ['edited' => true])));

        $this->settlement->settle($approval->runId);
    }

    /**
     * @param  array<array-key, mixed>  $edited
     *
     * @throws ApprovalException
     */
    private function check(Approval $approval, Run $run, int $userId, array $edited): void
    {
        if (! $this->review instanceof CallReview) {
            throw ApprovalException::cannotEdit();
        }

        /** @var array<string, mixed> $edited */
        $call = new ToolCall($approval->id, $approval->ability, $edited, position: $approval->position, index: $approval->index);
        $refusal = $this->review->refusalOfEdit($call, $run, $userId);

        if ($refusal !== null) {
            throw ApprovalException::invalidEdit($refusal);
        }
    }
}
