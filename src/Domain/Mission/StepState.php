<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Mission;

/**
 * A step of one mission: what it was when the mission started, and where it stands.
 */
final readonly class StepState
{
    /**
     * @param  list<string>  $after
     * @param  array<array-key, mixed>  $inputs  What its run was given, kept so that it is started the same way again.
     * @param  mixed  $result  What its agent answered.
     */
    public function __construct(
        public string $id,
        public StepKind $kind,
        public string $label,
        public string $agent = '',
        public array $after = [],
        public string $question = '',
        public StepStatus $status = StepStatus::Pending,
        public ?string $runId = null,
        public array $inputs = [],
        public mixed $result = null,
        public string $reason = '',
        public ?int $decidedBy = null,
    ) {}

    public static function of(MissionStep $step): self
    {
        return new self($step->id, $step->kind, $step->label, $step->agent, $step->after, $step->question);
    }

    /**
     * @param  array<array-key, mixed>  $inputs
     */
    public function running(string $runId, array $inputs): self
    {
        return $this->with(StepStatus::Running, $runId, $inputs);
    }

    public function waiting(): self
    {
        return $this->with(StepStatus::Waiting, $this->runId, $this->inputs);
    }

    public function done(mixed $result = null, ?int $decidedBy = null): self
    {
        return $this->with(StepStatus::Done, $this->runId, $this->inputs, $result, '', $decidedBy);
    }

    public function failed(string $reason, ?int $decidedBy = null): self
    {
        return $this->with(StepStatus::Failed, $this->runId, $this->inputs, null, $reason, $decidedBy);
    }

    public function skipped(): self
    {
        return $this->with(StepStatus::Skipped, $this->runId, $this->inputs);
    }

    /**
     * Without the content it handled.
     */
    public function erased(): self
    {
        return new self($this->id, $this->kind, $this->label, $this->agent, $this->after, $this->question, $this->status, $this->runId, [], null, '', $this->decidedBy);
    }

    /**
     * @param  array<array-key, mixed>  $inputs
     */
    private function with(StepStatus $status, ?string $runId, array $inputs, mixed $result = null, string $reason = '', ?int $decidedBy = null): self
    {
        return new self($this->id, $this->kind, $this->label, $this->agent, $this->after, $this->question, $status, $runId, $inputs, $result, $reason, $decidedBy);
    }
}
