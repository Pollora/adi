<?php

declare(strict_types=1);

namespace Pollora\Adi\Application;

use Closure;
use DateTimeImmutable;
use Pollora\Adi\AgentRegistry;
use Pollora\Adi\Domain\Approval\FourEyes;
use Pollora\Adi\Domain\Change\Application;
use Pollora\Adi\Domain\Change\ChangeStatus;
use Pollora\Adi\Domain\Change\RecordedChange;
use Pollora\Adi\Domain\Exception\AgentStoppedException;
use Pollora\Adi\Domain\Exception\ApprovalException;
use Pollora\Adi\Domain\Exception\ChangesetException;
use Pollora\Adi\Domain\Port\ChangesetApplication;
use Pollora\Adi\Domain\Port\ChangesetStore;
use Pollora\Adi\Domain\Port\KillSwitch;
use Pollora\Adi\Domain\Port\Reviewers;
use Pollora\Adi\Domain\Port\RunJournal;
use Pollora\Adi\Domain\Port\RunStore;
use Pollora\Adi\Domain\Port\UndoableChangesets;
use Pollora\Adi\Domain\Run\Retention;
use Pollora\Adi\Domain\Run\Run;
use Pollora\Adi\Domain\Run\RunEvent;
use Pollora\Adi\Domain\Run\RunEventType;
use Pollora\Adi\Domain\Run\RunStatus;
use Pollora\Adi\Domain\Tool\ToolCall;

/**
 * A person applies what a dry run proposed. Applying is approving: it takes the
 * same right, and nothing a run proposes is written without it.
 *
 * Give the id of the user who is asking, never one they sent.
 */
final readonly class ApplyChangeset
{
    /** @var Closure(): DateTimeImmutable */
    private Closure $now;

    /**
     * @param  Retention  $retention  Says how long a proposal can be applied.
     * @param  (Closure(): DateTimeImmutable)|null  $now  The clock.
     * @param  bool  $fourEyes  Whoever asked for a run cannot apply what it proposed.
     */
    public function __construct(
        private AgentRegistry $agents,
        private RunStore $runs,
        private RunJournal $journal,
        private ChangesetStore $changesets,
        private ChangesetApplication $application,
        private Reviewers $reviewers,
        private KillSwitch $killSwitch,
        private Retention $retention = new Retention,
        ?Closure $now = null,
        private bool $fourEyes = false,
    ) {
        $this->now = $now ?? static fn (): DateTimeImmutable => new DateTimeImmutable;
    }

    /**
     * Make the calls a run proposed, in their order. Every one is checked before the
     * first is made; one that fails then stops the rest, and is reported.
     *
     * @throws ApprovalException When this user may not.
     * @throws AgentStoppedException
     * @throws ChangesetException When nothing can be applied.
     */
    public function apply(string $runId, int $userId): Application
    {
        $run = $this->allowedRun($runId, $userId);

        // An undo of the run reads and writes the same changes.
        return $this->changesets instanceof UndoableChangesets
            ? $this->changesets->exclusively($run->id, fn (): Application => $this->make($run, $userId))
            : $this->make($run, $userId);
    }

    private function make(Run $run, int $userId): Application
    {
        $calls = $this->proposed($run);

        foreach ($calls as [$call, $changes]) {
            if (($why = $this->application->refusal($call, $run, $changes)) !== null) {
                throw ChangesetException::refused($run->id, $call->ability, $why);
            }
        }

        $this->record($run, RunEventType::ChangesetApplied, ['by' => $userId]);
        $applied = 0;

        foreach ($calls as [$call, $changes]) {
            // Read again each time, so that a stop ends the calls that are left.
            if ($this->killSwitch->stops($run->agentId) || ! $this->agents->isEnabled($run->agentId)) {
                return new Application($applied, count($calls), 'The agent was stopped.');
            }

            $where = ['position' => $call->position, 'index' => $call->index, 'ability' => $call->ability, 'by' => $userId];
            $this->record($run, RunEventType::ToolStarted, $where + ['arguments' => $call->arguments]);
            $result = $this->application->apply($call, $run, $changes);
            $this->record($run, RunEventType::ToolCalled, $where + ($result->failed() ? ['error' => $result->error] : ['content' => $result->content]));

            if ($result->failed()) {
                return new Application($applied, count($calls), $result->error);
            }

            $applied++;
        }

        return new Application($applied, count($calls));
    }

    /**
     * The run, if this person may apply what it proposed.
     */
    private function allowedRun(string $runId, int $userId): Run
    {
        if (! $this->reviewers->isPerson($userId)) {
            throw ApprovalException::notAPerson($userId);
        }

        // Before looking the run up: who may not apply learns nothing about it.
        if (! $this->reviewers->mayApprove($userId)) {
            throw ApprovalException::notAllowed($userId);
        }

        $run = $this->runs->find($runId);

        if ($run?->status !== RunStatus::Completed) {
            throw ChangesetException::notEnded($runId);
        }

        if (FourEyes::forbids($this->fourEyes, $run, $userId)) {
            throw ApprovalException::ownRequest($userId);
        }

        if ($this->killSwitch->stops($run->agentId) || ! $this->agents->isEnabled($run->agentId)) {
            throw AgentStoppedException::named($run->agentId);
        }

        return $run;
    }

    /**
     * The calls left to make, in the order they were asked for.
     *
     * @return list<array{ToolCall, non-empty-list<RecordedChange>}>
     */
    private function proposed(Run $run): array
    {
        $calls = [];
        $oldest = $this->retention->pendingCutoff(($this->now)());

        foreach ($this->changesets->of($run->id) as $change) {
            if (in_array($change->status, [ChangeStatus::Applying, ChangeStatus::Undoing], true)) {
                throw ChangesetException::underway($run->id);
            }

            if ($change->status !== ChangeStatus::Pending) {
                continue;
            }

            // Checked here too: the purge may not have run.
            if ($change->createdAt <= $oldest) {
                throw ChangesetException::expired($run->id);
            }

            $calls[$change->position.':'.$change->index][] = $change;
        }

        if ($calls === []) {
            throw ChangesetException::nothingProposed($run->id);
        }

        return array_values(array_map(function (array $changes) use ($run): array {
            $first = $changes[0];
            $call = new ToolCall($first->callId, $first->ability, $first->arguments, position: $first->position, index: $first->index);

            if (! $this->agents->has($run->agentId) || ! $this->agents->get($run->agentId)->mayUse($call->ability)) {
                throw ChangesetException::refused($run->id, $call->ability, 'This agent may not use this ability.');
            }

            return [$call, $changes];
        }, $calls));
    }

    /**
     * @param  array<string, mixed>  $details
     */
    private function record(Run $run, RunEventType $type, array $details): void
    {
        $this->journal->record(new RunEvent($run->id, $type, ($this->now)(), $details));
    }
}
