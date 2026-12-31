<?php

declare(strict_types=1);

namespace Pollora\Adi\Application;

use DateTimeImmutable;
use Pollora\Adi\Domain\Mission\MissionRun;
use Pollora\Adi\Domain\Mission\StepState;
use Pollora\Adi\Domain\Mission\StepStatus;
use Pollora\Adi\Domain\Port\RunJournal;
use Pollora\Adi\Domain\Port\RunStore;
use Pollora\Adi\Domain\Run\Run;
use Pollora\Adi\Domain\Run\RunEvent;
use Pollora\Adi\Domain\Run\RunEventType;
use Pollora\Adi\Domain\Run\RunStatus;

/**
 * Cancels the runs a mission that ended left open.
 */
final readonly class CancelMissionRuns
{
    private const string REASON = 'Its mission ended.';

    private const int ATTEMPTS = 3;

    public function __construct(private RunStore $runs, private RunJournal $journal) {}

    /**
     * @return bool Whether none of its runs is left open.
     */
    public function cancel(MissionRun $mission): bool
    {
        $closed = true;

        foreach ($mission->steps as $step) {
            if ($this->started($step)) {
                $closed = $this->end((string) $step->runId) && $closed;
            }
        }

        return $closed;
    }

    private function started(StepState $step): bool
    {
        return $step->runId !== null && $step->status !== StepStatus::Done;
    }

    private function end(string $runId): bool
    {
        for ($attempt = 0; $attempt < self::ATTEMPTS; $attempt++) {
            $run = $this->runs->find($runId);

            if (! $run instanceof Run || ! $run->status->canBecome(RunStatus::Cancelled)) {
                return true;
            }

            $now = new DateTimeImmutable;

            if ($this->runs->update($run->become(RunStatus::Cancelled, $now, self::REASON)) instanceof Run) {
                $this->journal->record(new RunEvent($runId, RunEventType::StatusChanged, $now, ['status' => RunStatus::Cancelled->value, 'reason' => self::REASON]));

                return true;
            }
        }

        return false;
    }
}
