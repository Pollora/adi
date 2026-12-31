<?php

declare(strict_types=1);

namespace Pollora\Adi\Application;

use Closure;
use DateTimeImmutable;
use JsonException;
use Pollora\Adi\Domain\Agent\Trigger;
use Pollora\Adi\Domain\Exception\AgentNotFoundException;
use Pollora\Adi\Domain\Exception\AgentStoppedException;
use Pollora\Adi\Domain\Exception\InvalidRunInputException;
use Pollora\Adi\Domain\Exception\InvalidStepResultException;
use Pollora\Adi\Domain\Exception\MissionException;
use Pollora\Adi\Domain\Mission\MissionRun;
use Pollora\Adi\Domain\Mission\MissionStatus;
use Pollora\Adi\Domain\Mission\MissionStep;
use Pollora\Adi\Domain\Mission\StepKind;
use Pollora\Adi\Domain\Mission\StepState;
use Pollora\Adi\Domain\Mission\StepStatus;
use Pollora\Adi\Domain\Model\MessageRole;
use Pollora\Adi\Domain\Port\ConversationStore;
use Pollora\Adi\Domain\Port\MissionStore;
use Pollora\Adi\Domain\Port\RunStore;
use Pollora\Adi\Domain\Run\Run;
use Pollora\Adi\Domain\Run\RunStatus;
use Pollora\Adi\Domain\Uuid;
use Pollora\Adi\MissionRegistry;
use Throwable;

/**
 * Moves a mission as far as its runs let it: reads what ended, starts what is ready.
 *
 * Safe to call any number of times, by any number of processes: every change is written
 * over the revision it was read at, and a run is only started once it is written down.
 */
final readonly class AdvanceMission
{
    private const int ATTEMPTS = 5;

    /** Bytes of an answer passed on to the next steps. */
    private const int RESULT_LIMIT = 20000;

    /** @var Closure(): DateTimeImmutable */
    private Closure $now;

    /**
     * @param  (Closure(): DateTimeImmutable)|null  $now  The clock.
     */
    public function __construct(
        private MissionRegistry $missions,
        private MissionStore $store,
        private RunStore $runs,
        private ConversationStore $conversations,
        private StartRun $start,
        private CancelMissionRuns $cancel,
        ?Closure $now = null,
    ) {
        $this->now = $now ?? static fn (): DateTimeImmutable => new DateTimeImmutable;
    }

    /**
     * Whether something can be done: a run has ended or was never started, a step is
     * ready, or a mission that ended is not closed yet.
     */
    public function actionable(string $id): bool
    {
        $mission = $this->store->find($id);

        if (! $mission instanceof MissionRun) {
            return false;
        }

        if ($mission->status->isOver()) {
            return ! $mission->closed;
        }

        foreach ($mission->steps as $step) {
            if ($step->status === StepStatus::Pending && $mission->ready($step)) {
                return true;
            }

            if ($step->status === StepStatus::Running) {
                $run = $this->runs->find((string) $step->runId);

                if (! $run instanceof Run || $run->status->isFinal()) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @return bool Whether the mission is over.
     *
     * @throws MissionException
     */
    public function advance(string $id): bool
    {
        for ($attempt = 0; $attempt < self::ATTEMPTS; $attempt++) {
            $mission = $this->store->find($id);

            if (! $mission instanceof MissionRun) {
                return true;
            }

            if ($mission->status->isOver()) {
                $this->cancel->cancel($mission);

                return true;
            }

            $moved = $this->collected($mission);
            $moved = $this->readied($moved);

            // What a checkpoint passed by itself lets go on.
            while ($moved->dryRun && $this->passed($moved)) {
                $moved = $this->readied($moved);
            }

            $moved = $moved->settled(($this->now)());

            if ($this->same($mission, $moved)) {
                $written = $mission;
            } else {
                $written = $this->store->update($moved);
            }

            if (! $written instanceof MissionRun) {
                continue;
            }

            if ($written->status->isOver()) {
                $this->cancel->cancel($written);

                return true;
            }

            $this->launch($written);

            return false;
        }

        return false;
    }

    /**
     * Cancel what a mission that ended left open.
     *
     * @return bool Whether it is over and none of its runs is left open.
     */
    public function cleared(string $id): bool
    {
        $mission = $this->store->find($id);

        return $mission instanceof MissionRun && $mission->status->isOver() && $this->cancel->cancel($mission);
    }

    /**
     * Read the results of the runs that ended.
     */
    public function collect(string $id): void
    {
        for ($attempt = 0; $attempt < self::ATTEMPTS; $attempt++) {
            $mission = $this->store->find($id);

            if (! $mission instanceof MissionRun || $mission->status->isOver()) {
                return;
            }

            $moved = $this->collected($mission)->settled(($this->now)());

            if ($this->same($mission, $moved) || $this->store->update($moved) instanceof MissionRun) {
                return;
            }
        }
    }

    private function collected(MissionRun $mission): MissionRun
    {
        foreach ($mission->steps as $step) {
            if ($step->status !== StepStatus::Running) {
                continue;
            }

            $run = $this->runs->find((string) $step->runId);

            if (! $run instanceof Run || ! $run->status->isFinal()) {
                continue;
            }

            if ($run->status !== RunStatus::Completed) {
                return $this->fail($mission, $step, sprintf('Its run ended as %s.%s', $run->status->value, $run->reason === null || $run->reason === '' ? '' : ' '.$run->reason));
            }

            $answer = $this->answer($run->id);

            if ($answer === null) {
                return $this->fail($mission, $step, 'What its agent answered was erased before it could be read.');
            }

            // Cut short, a structure would reach the next step broken.
            if (strlen($answer) > self::RESULT_LIMIT) {
                return $this->fail($mission, $step, sprintf('Its answer is too long to be handed on: %d bytes at most.', self::RESULT_LIMIT));
            }

            $mission = $mission->withStep($step->done($this->read($answer)));
        }

        return $mission;
    }

    /**
     * Claim the steps that are ready, without starting anything yet.
     */
    private function readied(MissionRun $mission): MissionRun
    {
        if ($mission->status->isOver()) {
            return $mission;
        }

        foreach ($mission->steps as $step) {
            if ($step->status !== StepStatus::Pending || ! $mission->ready($step)) {
                continue;
            }

            if ($step->kind === StepKind::Checkpoint) {
                // A dry run writes nothing, so there is nothing for a person to let through.
                $mission = $mission->withStep($mission->dryRun ? $step->done() : $step->waiting());

                continue;
            }

            $declared = $this->missions->get($mission->missionId)?->step($step->id);

            // A deployment may have changed the mission since it started.
            if (! $declared instanceof MissionStep || $declared->agent !== $step->agent) {
                return $this->fail($mission, $step, 'The code no longer declares this step as it was.');
            }

            try {
                $handed = $mission->handedTo($step);
                $inputs = $declared->task instanceof Closure
                    ? ($declared->task)($mission->resultsBefore($step))
                    : ($handed === [] ? [] : ['results_of_the_steps_before' => $handed]);
            } catch (InvalidStepResultException $refused) {
                return $this->fail($mission, $step, $refused->getMessage());
            } catch (Throwable $error) {
                // Its message may hold what a model answered: only its class is kept.
                return $this->fail($mission, $step, sprintf('Its task could not be made (%s).', $error::class));
            }

            if ($this->readOutside($mission)) {
                $inputs[Run::OUTSIDE_CONTENT] = true;
            }

            $mission = $mission->withStep($step->running(Uuid::v4(), $inputs));
        }

        return $mission;
    }

    /**
     * Whether a step that ended read what third parties wrote, or was handed it: what
     * it answered may carry their instructions to the next one.
     */
    private function readOutside(MissionRun $mission): bool
    {
        foreach ($mission->steps as $step) {
            if ($step->status !== StepStatus::Done || $step->runId === null) {
                continue;
            }

            if (($step->inputs[Run::OUTSIDE_CONTENT] ?? false) === true) {
                return true;
            }

            foreach ($this->conversations->of($step->runId) as $message) {
                foreach ($message->toolResults as $result) {
                    if (is_array($result->content) && array_key_exists('untrusted_content', $result->content)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * Start the runs written down and not there: new ones, and those a process died before starting.
     */
    private function launch(MissionRun $mission): void
    {
        foreach ($mission->steps as $step) {
            if ($step->status !== StepStatus::Running || $this->runs->find((string) $step->runId) instanceof Run) {
                continue;
            }

            // Cancelled or decided meanwhile: nothing more is started.
            if ($this->store->find($mission->id)?->revision !== $mission->revision) {
                return;
            }

            try {
                $this->start->start(
                    $step->agent,
                    Trigger::mission($mission->missionId),
                    $step->inputs,
                    $mission->initiatedBy,
                    occurrence: $mission->id.':'.$step->id,
                    dryRun: $mission->dryRun,
                    id: (string) $step->runId,
                    delegated: $mission->delegated,
                );

                // Ended while the run was being queued: nothing of it stays open.
                if ($this->endedSince($mission->id)) {
                    $this->cleared($mission->id);

                    return;
                }
            } catch (AgentStoppedException|AgentNotFoundException|InvalidRunInputException $error) {
                // Anything else, such as a database away, leaves the step written: it is started again later.
                $moved = $this->fail($mission, $step, 'Its agent could not be started. '.$error->getMessage())->settled(($this->now)());
                $written = $this->store->update($moved);

                if ($written instanceof MissionRun) {
                    $this->cancel->cancel($written);
                }

                return;
            }
        }
    }

    private function endedSince(string $id): bool
    {
        $mission = $this->store->find($id);

        return $mission instanceof MissionRun && $mission->status->isOver();
    }

    /**
     * Whether a step became ready and is still to be claimed.
     */
    private function passed(MissionRun $mission): bool
    {
        return ! $mission->status->isOver()
            && array_filter($mission->steps, static fn (StepState $step): bool => $step->status === StepStatus::Pending && $mission->ready($step)) !== [];
    }

    private function fail(MissionRun $mission, StepState $step, string $reason): MissionRun
    {
        return $mission->withStep($step->failed($reason))->ended(MissionStatus::Failed, sprintf('Step "%s" failed. %s', $step->label, $reason), ($this->now)());
    }

    private function same(MissionRun $one, MissionRun $other): bool
    {
        return $one->status === $other->status && $one->steps == $other->steps;
    }

    /**
     * The last thing the agent said; null once erased.
     */
    private function answer(string $runId): ?string
    {
        $messages = $this->conversations->of($runId);
        $last = $messages === [] ? null : $messages[count($messages) - 1];

        return $last !== null && $last->role === MessageRole::Model ? $last->text : null;
    }

    /**
     * An answer written as JSON is handed on as what it holds.
     */
    private function read(string $answer): mixed
    {
        try {
            $value = json_decode($answer, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return $answer;
        }

        return is_array($value) ? $value : $answer;
    }
}
