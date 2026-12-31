<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Mission;

use DateTimeImmutable;

/**
 * One mission at work. Closed once it is over and nothing of it is left open.
 */
final readonly class MissionRun
{
    /**
     * @param  array<string, StepState>  $steps  By id, in the order declared.
     * @param  int  $revision  Grows with each write, so that no write goes over another.
     */
    public function __construct(
        public string $id,
        public string $missionId,
        public string $label,
        public array $steps,
        public ?int $initiatedBy,
        public DateTimeImmutable $createdAt,
        public DateTimeImmutable $changedAt,
        public bool $dryRun = false,
        public MissionStatus $status = MissionStatus::Running,
        public string $reason = '',
        public int $revision = 0,
        public bool $closed = false,
        public bool $delegated = false,
    ) {}

    public function withStep(StepState $step): self
    {
        return $this->copy([$step->id => $step] + $this->steps, $this->status, $this->reason, $this->changedAt, $this->revision);
    }

    /**
     * The status its steps add up to. One that is over stays over.
     */
    public function settled(DateTimeImmutable $now): self
    {
        if ($this->status->isOver()) {
            return $this->copy($this->steps, $this->status, $this->reason, $now, $this->revision);
        }

        $of = array_map(static fn (StepState $step): StepStatus => $step->status, array_values($this->steps));
        $status = match (true) {
            array_filter($of, static fn (StepStatus $one): bool => $one !== StepStatus::Done) === [] => MissionStatus::Completed,
            ! in_array(StepStatus::Running, $of, true) && in_array(StepStatus::Waiting, $of, true) => MissionStatus::Waiting,
            default => MissionStatus::Running,
        };

        return $this->copy($this->steps, $status, $this->reason, $now, $this->revision);
    }

    /**
     * Over before its end: what was not started never will be.
     */
    public function ended(MissionStatus $status, string $reason, DateTimeImmutable $now): self
    {
        $steps = array_map(
            static fn (StepState $step): StepState => in_array($step->status, [StepStatus::Pending, StepStatus::Waiting, StepStatus::Running], true) ? $step->skipped() : $step,
            $this->steps,
        );

        return $this->copy($steps, $status, $reason, $now, $this->revision);
    }

    public function atRevision(int $revision): self
    {
        return $this->copy($this->steps, $this->status, $this->reason, $this->changedAt, $revision);
    }

    public function erased(): self
    {
        return $this->copy(array_map(static fn (StepState $step): StepState => $step->erased(), $this->steps), $this->status, '', $this->changedAt, $this->revision);
    }

    /**
     * @return array<string, mixed> What the done steps answered, by id.
     */
    public function results(): array
    {
        return array_map(
            static fn (StepState $step): mixed => $step->result,
            array_filter($this->steps, static fn (StepState $step): bool => $step->status === StepStatus::Done),
        );
    }

    /**
     * What the steps before a step answered, by id, whatever else runs beside it.
     *
     * @return array<string, mixed>
     */
    public function resultsBefore(StepState $step): array
    {
        $before = [];
        $waited = $step->after;

        while ($waited !== []) {
            $id = array_shift($waited);
            $one = $this->steps[$id] ?? null;

            if ($one instanceof StepState && ! array_key_exists($id, $before)) {
                $before[$id] = $one->result;
                $waited = [...$waited, ...$one->after];
            }
        }

        return array_intersect_key($this->results(), $before);
    }

    /**
     * What a step is given when it says nothing else: the answers of the agents it waits
     * for, looking past the checkpoints, which answer nothing.
     *
     * @return array<string, mixed>
     */
    public function handedTo(StepState $step): array
    {
        $handed = [];
        $seen = [];
        $waited = $step->after;

        while ($waited !== []) {
            $id = array_shift($waited);
            $one = $this->steps[$id] ?? null;

            if (! $one instanceof StepState || isset($seen[$id])) {
                continue;
            }

            $seen[$id] = true;

            if ($one->kind === StepKind::Checkpoint) {
                $waited = [...$waited, ...$one->after];
            } else {
                $handed[$id] = $one->result;
            }
        }

        return $handed;
    }

    /**
     * Whether every step a step waits for is done.
     */
    public function ready(StepState $step): bool
    {
        foreach ($step->after as $id) {
            if (($this->steps[$id] ?? null)?->status !== StepStatus::Done) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<string, StepState>  $steps
     */
    private function copy(array $steps, MissionStatus $status, string $reason, DateTimeImmutable $changedAt, int $revision): self
    {
        // The union in withStep() puts the changed step first: the declared order is kept.
        $ordered = [];

        foreach (array_keys($this->steps) as $id) {
            $ordered[$id] = $steps[$id];
        }

        return new self($this->id, $this->missionId, $this->label, $ordered, $this->initiatedBy, $this->createdAt, $changedAt, $this->dryRun, $status, $reason, $revision, $this->closed, $this->delegated);
    }
}
