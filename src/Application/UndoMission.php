<?php

declare(strict_types=1);

namespace Pollora\Adi\Application;

use Pollora\Adi\Domain\Change\ChangeStatus;
use Pollora\Adi\Domain\Change\RecordedChange;
use Pollora\Adi\Domain\Change\Reversal;
use Pollora\Adi\Domain\Exception\ApprovalException;
use Pollora\Adi\Domain\Exception\ChangesetException;
use Pollora\Adi\Domain\Exception\MissionException;
use Pollora\Adi\Domain\Mission\MissionRun;
use Pollora\Adi\Domain\Mission\StepState;
use Pollora\Adi\Domain\Port\ChangesetStore;
use Pollora\Adi\Domain\Port\MissionStore;
use Pollora\Adi\Domain\Port\Reviewers;
use Pollora\Adi\Domain\Port\RunStore;
use Pollora\Adi\Domain\Run\Run;

/**
 * Undoes what the runs of a mission wrote, the run that ended last first.
 */
final readonly class UndoMission
{
    public function __construct(
        private MissionStore $store,
        private RunStore $runs,
        private ChangesetStore $changesets,
        private Reviewers $reviewers,
        private UndoRun $undo,
    ) {}

    /**
     * @return array<string, Reversal|string> By step, in the order undone, for the steps that
     *                                        wrote something: what was done, or why nothing was.
     *
     * @throws MissionException
     */
    public function undo(string $id, int $userId): array
    {
        // Before looking the mission up: who may not undo learns nothing about it.
        if (! $this->reviewers->isPerson($userId) || ! $this->reviewers->mayApprove($userId)) {
            throw MissionException::notAllowed();
        }

        $mission = $this->store->find($id) ?? throw MissionException::unknownRun($id);

        if (! $mission->status->isOver()) {
            throw MissionException::notOver();
        }

        $done = [];

        foreach ($this->writers($mission) as $step => $runId) {
            try {
                $done[$step] = $this->undo->undo($runId, $userId);
            } catch (ApprovalException|ChangesetException $error) {
                $done[$step] = $error->getMessage();
            }

            // Undoing what came before over a change that stayed could lose it.
            if (! $done[$step] instanceof Reversal || ! $done[$step]->complete()) {
                break;
            }
        }

        return $done;
    }

    /**
     * @return array<string, string> The run of each step that left something to undo, the last one first.
     */
    private function writers(MissionRun $mission): array
    {
        $written = [];
        $ended = [];

        foreach ($mission->steps as $step) {
            $run = $this->ran($step);

            if (! $run instanceof Run) {
                continue;
            }

            $left = array_filter($this->changesets->of($run->id), static fn (RecordedChange $change): bool => ! in_array($change->status, [ChangeStatus::Pending, ChangeStatus::Discarded, ChangeStatus::Undone], true));

            if ($left !== []) {
                $written[$step->id] = $run->id;
                $ended[$step->id] = $run->changedAt->format('U.u');
            }
        }

        // Steps are declared after those they wait for: that order settles runs ended in the same second.
        $written = array_reverse($written, true);
        uksort($written, static fn (string $one, string $other): int => $ended[$other] <=> $ended[$one]);

        return $written;
    }

    private function ran(StepState $step): ?Run
    {
        return $step->runId === null ? null : $this->runs->find($step->runId);
    }
}
