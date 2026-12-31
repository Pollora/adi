<?php

declare(strict_types=1);

namespace Pollora\Adi\Application;

use DateTimeImmutable;
use Pollora\Adi\Domain\Exception\MissionException;
use Pollora\Adi\Domain\Mission\MissionRun;
use Pollora\Adi\Domain\Mission\MissionStatus;
use Pollora\Adi\Domain\Mission\StepStatus;
use Pollora\Adi\Domain\Port\MissionStore;
use Pollora\Adi\Domain\Port\MissionWaker;
use Pollora\Adi\Domain\Port\Reviewers;

/**
 * What a person says about a mission: go on or not at a checkpoint, or stop altogether.
 */
final readonly class DecideMission
{
    private const int ATTEMPTS = 5;

    /**
     * @param  bool  $fourEyes  Whoever started a mission cannot approve its checkpoints.
     */
    public function __construct(
        private MissionStore $store,
        private Reviewers $reviewers,
        private CancelMissionRuns $runs,
        private MissionWaker $waker,
        private bool $fourEyes = false,
    ) {}

    /**
     * @throws MissionException
     */
    public function decide(string $id, string $stepId, bool $approved, int $userId): MissionRun
    {
        $this->person($userId);

        return $this->change($id, function (MissionRun $mission) use ($stepId, $approved, $userId): MissionRun {
            $step = $mission->steps[$stepId] ?? null;

            if ($step?->status !== StepStatus::Waiting) {
                throw MissionException::notWaiting($stepId);
            }

            if ($approved && $this->fourEyes && $mission->initiatedBy === $userId) {
                throw MissionException::ownMission();
            }

            if ($approved) {
                return $mission->withStep($step->done(decidedBy: $userId))->settled(new DateTimeImmutable);
            }

            $reason = sprintf('Refused at "%s".', $step->label);

            return $mission->withStep($step->failed($reason, $userId))->ended(MissionStatus::Cancelled, $reason, new DateTimeImmutable);
        });
    }

    /**
     * @throws MissionException
     */
    public function cancel(string $id, int $userId): MissionRun
    {
        $this->person($userId);

        return $this->change($id, static fn (MissionRun $mission): MissionRun => $mission->ended(MissionStatus::Cancelled, 'Cancelled by a person.', new DateTimeImmutable));
    }

    /**
     * Whoever started a mission may stop it, approver or not. The caller has checked
     * that this person may give tasks.
     *
     * @throws MissionException When it is not theirs, over or unknown.
     */
    public function cancelOwn(string $id, int $userId): MissionRun
    {
        if (! $this->reviewers->isPerson($userId)) {
            throw MissionException::notAllowed();
        }

        if ($this->store->find($id)?->initiatedBy !== $userId) {
            throw MissionException::unknownRun($id);
        }

        return $this->change($id, static fn (MissionRun $mission): MissionRun => $mission->ended(MissionStatus::Cancelled, 'Cancelled by a person.', new DateTimeImmutable));
    }

    /**
     * @param  callable(MissionRun): MissionRun  $change
     */
    private function change(string $id, callable $change): MissionRun
    {
        for ($attempt = 0; $attempt < self::ATTEMPTS; $attempt++) {
            $mission = $this->store->find($id) ?? throw MissionException::unknownRun($id);

            if ($mission->status->isOver()) {
                throw MissionException::alreadyOver();
            }

            $written = $this->store->update($change($mission));

            if ($written instanceof MissionRun) {
                // Asked first: should this process stop here, the job still cancels what is left open.
                $this->waker->wake($id);

                if ($written->status->isOver()) {
                    $this->runs->cancel($written);
                }

                return $written;
            }
        }

        throw MissionException::storage('it kept changing.');
    }

    private function person(int $userId): void
    {
        if (! $this->reviewers->isPerson($userId) || ! $this->reviewers->mayApprove($userId)) {
            throw MissionException::notAllowed();
        }
    }
}
