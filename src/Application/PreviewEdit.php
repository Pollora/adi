<?php

declare(strict_types=1);

namespace Pollora\Adi\Application;

use Pollora\Adi\Domain\Approval\Approval;
use Pollora\Adi\Domain\Change\Change;
use Pollora\Adi\Domain\Exception\ApprovalException;
use Pollora\Adi\Domain\Port\ApprovalStore;
use Pollora\Adi\Domain\Port\CallReview;
use Pollora\Adi\Domain\Port\ChangePreview;
use Pollora\Adi\Domain\Port\RunStore;
use Pollora\Adi\Domain\Run\RunStatus;
use Pollora\Adi\Domain\Tool\ToolCall;

/**
 * Shows what changed arguments would do, before they are approved. Arguments that
 * name something else than asked show nothing to who may not act on it. The caller
 * has checked that this person may approve.
 */
final readonly class PreviewEdit
{
    public function __construct(
        private ApprovalStore $approvals,
        private RunStore $runs,
        private CallReview $review,
        private ChangePreview $preview,
    ) {}

    /**
     * @param  array<string, mixed>  $arguments
     * @return list<Change>|null Null when the ability cannot say what it would change.
     *
     * @throws ApprovalException
     */
    public function preview(string $approvalId, array $arguments, int $userId): ?array
    {
        $approval = $this->approvals->find($approvalId);

        if (! $approval instanceof Approval) {
            throw ApprovalException::unknown($approvalId);
        }

        $run = $this->runs->find($approval->runId);

        if ($run?->status !== RunStatus::AwaitingApproval) {
            throw ApprovalException::runNotWaiting($approval->runId);
        }

        $call = new ToolCall($approval->id, $approval->ability, $arguments, position: $approval->position, index: $approval->index);
        $refusal = $this->review->refusalOfEdit($call, $run, $userId);

        if ($refusal !== null) {
            throw ApprovalException::invalidEdit($refusal);
        }

        return $this->preview->preview($call, $run);
    }
}
