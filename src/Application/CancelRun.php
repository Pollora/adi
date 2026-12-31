<?php

declare(strict_types=1);

namespace Pollora\Adi\Application;

use Closure;
use DateTimeImmutable;
use Pollora\Adi\Domain\Exception\ApprovalException;
use Pollora\Adi\Domain\Port\Reviewers;
use Pollora\Adi\Domain\Port\RunJournal;
use Pollora\Adi\Domain\Port\RunStore;
use Pollora\Adi\Domain\Run\Run;
use Pollora\Adi\Domain\Run\RunEvent;
use Pollora\Adi\Domain\Run\RunEventType;
use Pollora\Adi\Domain\Run\RunStatus;

/**
 * A person ends one run.
 *
 * A run being carried reads its status before each model call and each tool call, and
 * stops there: what is already on its way is not interrupted, and nothing it wrote is
 * taken back.
 */
final readonly class CancelRun
{
    /** A run being carried may be stored between the read and the write. */
    private const int ATTEMPTS = 5;

    private const string REASON = 'Cancelled by a person.';

    /** @var Closure(): DateTimeImmutable */
    private Closure $now;

    /**
     * @param  (Closure(): DateTimeImmutable)|null  $now  The clock.
     */
    public function __construct(
        private RunStore $runs,
        private RunJournal $journal,
        private Reviewers $reviewers,
        ?Closure $now = null,
    ) {
        $this->now = $now ?? static fn (): DateTimeImmutable => new DateTimeImmutable;
    }

    /**
     * @return Run The cancelled run.
     *
     * @throws ApprovalException When the user may not, or the run is over or unknown.
     */
    public function cancel(string $runId, int $userId): Run
    {
        if (! $this->reviewers->isPerson($userId)) {
            throw ApprovalException::notAPerson($userId);
        }

        if (! $this->reviewers->mayApprove($userId)) {
            throw ApprovalException::notAllowed($userId);
        }

        return $this->end($runId, $userId);
    }

    /**
     * Whoever asked for a run may stop it, approver or not. The caller has checked that
     * this person may give tasks.
     *
     * @return Run The cancelled run.
     *
     * @throws ApprovalException When it is not theirs, over or unknown.
     */
    public function cancelOwn(string $runId, int $userId): Run
    {
        if (! $this->reviewers->isPerson($userId)) {
            throw ApprovalException::notAPerson($userId);
        }

        if ($this->runs->find($runId)?->initiatedBy !== $userId) {
            throw ApprovalException::runNotCancellable($runId);
        }

        return $this->end($runId, $userId);
    }

    private function end(string $runId, int $userId): Run
    {
        for ($attempt = 0; $attempt < self::ATTEMPTS; $attempt++) {
            $run = $this->runs->find($runId);

            if (! $run instanceof Run || ! $run->status->canBecome(RunStatus::Cancelled)) {
                break;
            }

            $now = ($this->now)();
            $cancelled = $this->runs->update($run->become(RunStatus::Cancelled, $now, self::REASON));

            if ($cancelled instanceof Run) {
                $this->journal->record(new RunEvent($runId, RunEventType::StatusChanged, $now, ['status' => RunStatus::Cancelled->value, 'reason' => self::REASON, 'by' => $userId]));

                return $cancelled;
            }
        }

        throw ApprovalException::runNotCancellable($runId);
    }
}
