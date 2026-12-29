<?php

declare(strict_types=1);

namespace Pollora\Adi\Application;

use Closure;
use DateTimeImmutable;
use Pollora\Adi\Domain\Approval\Approval;
use Pollora\Adi\Domain\Exception\DispatchException;
use Pollora\Adi\Domain\Port\ApprovalStore;
use Pollora\Adi\Domain\Port\Dispatcher;
use Pollora\Adi\Domain\Port\RunJournal;
use Pollora\Adi\Domain\Port\RunStore;
use Pollora\Adi\Domain\Run\Run;
use Pollora\Adi\Domain\Run\RunEvent;
use Pollora\Adi\Domain\Run\RunEventType;
use Pollora\Adi\Domain\Run\RunStatus;

/**
 * Acts on the decisions taken for a waiting run: one refusal ends it, and once
 * every call is approved it is sent to carry on.
 *
 * Safe to call any number of times, after a decision as from the sweep.
 */
final readonly class SettleRun
{
    private const string REFUSED = 'A reviewer refused what the agent asked to do.';

    /** @var Closure(): DateTimeImmutable */
    private Closure $now;

    /**
     * @param  (Closure(): DateTimeImmutable)|null  $now  The clock.
     */
    public function __construct(
        private RunStore $runs,
        private RunJournal $journal,
        private ApprovalStore $approvals,
        private Dispatcher $dispatcher,
        ?Closure $now = null,
    ) {
        $this->now = $now ?? static fn (): DateTimeImmutable => new DateTimeImmutable;
    }

    public function settle(string $runId): void
    {
        $run = $this->runs->find($runId);

        if ($run?->status !== RunStatus::AwaitingApproval) {
            return;
        }

        $approvals = $this->approvals->forRun($runId);

        if ($approvals === []) {
            return;
        }

        if (array_filter($approvals, static fn (Approval $approval): bool => $approval->approved === false) !== []) {
            $this->cancel($run);

            return;
        }

        if (array_filter($approvals, static fn (Approval $approval): bool => $approval->approved !== true) === []) {
            $this->send($run);
        }
    }

    /**
     * The runs a decision was taken for and that did not move since a moment.
     *
     * @return list<string>
     */
    public function left(DateTimeImmutable $since, int $limit): array
    {
        return $this->approvals->settled($since, $limit);
    }

    private function cancel(Run $run): void
    {
        $now = ($this->now)();

        if ($this->runs->update($run->become(RunStatus::Cancelled, $now, self::REFUSED)) instanceof Run) {
            $this->journal->record(new RunEvent($run->id, RunEventType::StatusChanged, $now, ['status' => RunStatus::Cancelled->value, 'reason' => self::REFUSED]));
        }
    }

    /**
     * Written before it is sent, so that the worker reads the version it will take, and
     * so that a run refused because its agent is full goes behind the others.
     */
    private function send(Run $run): void
    {
        if (! $this->runs->update($run->resent(($this->now)())) instanceof Run) {
            return;
        }

        try {
            $this->dispatcher->dispatch($run->id);
        } catch (DispatchException) {
            // The decision is stored: the sweep sends the run again.
        }
    }
}
