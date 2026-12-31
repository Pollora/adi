<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Run;

use DateTimeImmutable;
use Pollora\Adi\Domain\Agent\Trigger;
use Pollora\Adi\Domain\Exception\InvalidRunTransitionException;
use Pollora\Adi\Domain\Money;

/**
 * One execution of an agent.
 *
 * Immutable: each change returns a new run, so a store can compare the state it
 * read with the one it writes.
 */
final readonly class Run
{
    /** The input that says what the run is handed comes from third parties: it writes nothing unseen. */
    public const string OUTSIDE_CONTENT = 'adi_read_outside_content';

    /**
     * @param  array<array-key, mixed>  $inputs
     * @param  int|null  $initiatedBy  The user who asked for the run, whose rights then bound it.
     * @param  int  $revision  Which stored version of the run this was read from.
     * @param  bool  $dryRun  Whether it writes nothing, and only proposes its changes. Set when
     *                        queued, for good.
     * @param  bool  $delegated  Whether an outside assistant asked for it, through adi's
     *                           abilities. It then draws from the envelope set aside for those.
     */
    private function __construct(
        public string $id,
        public string $agentId,
        public Trigger $trigger,
        public IdempotencyKey $key,
        public array $inputs,
        public ?int $initiatedBy,
        public RunStatus $status,
        public Money $cost,
        public int $steps,
        public DateTimeImmutable $queuedAt,
        public DateTimeImmutable $changedAt,
        public ?string $reason,
        public int $revision = 0,
        public bool $dryRun = false,
        public bool $delegated = false,
    ) {}

    /**
     * @param  array<array-key, mixed>  $inputs
     */
    public static function queue(
        string $id,
        string $agentId,
        Trigger $trigger,
        IdempotencyKey $key,
        DateTimeImmutable $at,
        array $inputs = [],
        ?int $initiatedBy = null,
        bool $dryRun = false,
        bool $delegated = false,
    ): self {
        return new self($id, $agentId, $trigger, $key, $inputs, $initiatedBy, RunStatus::Queued, Money::zero(), 0, $at, $at, null, 0, $dryRun, $delegated);
    }

    /**
     * Rebuild a run read from storage.
     *
     * @param  array<array-key, mixed>  $inputs
     */
    public static function restore(
        string $id,
        string $agentId,
        Trigger $trigger,
        IdempotencyKey $key,
        array $inputs,
        ?int $initiatedBy,
        RunStatus $status,
        Money $cost,
        int $steps,
        DateTimeImmutable $queuedAt,
        DateTimeImmutable $changedAt,
        ?string $reason,
        int $revision = 0,
        bool $dryRun = false,
        bool $delegated = false,
    ): self {
        return new self($id, $agentId, $trigger, $key, $inputs, $initiatedBy, $status, $cost, $steps, $queuedAt, $changedAt, $reason, $revision, $dryRun, $delegated);
    }

    /**
     * The same run as a store holds it after writing it.
     */
    public function atRevision(int $revision): self
    {
        return new self($this->id, $this->agentId, $this->trigger, $this->key, $this->inputs, $this->initiatedBy, $this->status, $this->cost, $this->steps, $this->queuedAt, $this->changedAt, $this->reason, $revision, $this->dryRun, $this->delegated);
    }

    /**
     * @param  string|null  $reason  Why, in words an administrator can read.
     *
     * @throws InvalidRunTransitionException
     */
    public function become(RunStatus $status, DateTimeImmutable $at, ?string $reason = null): self
    {
        if (! $this->status->canBecome($status)) {
            throw InvalidRunTransitionException::between($this->id, $this->status, $status);
        }

        return $this->with($status, $this->cost, $this->steps, $at, $reason);
    }

    /**
     * The run that waits, queued or approved, sent to a worker once more. It goes behind
     * the runs not sent since.
     *
     * @throws InvalidRunTransitionException When the run is in another status.
     */
    public function resent(DateTimeImmutable $at): self
    {
        if (! in_array($this->status, [RunStatus::Queued, RunStatus::AwaitingApproval], true)) {
            throw InvalidRunTransitionException::resendOutsideQueued($this->id, $this->status);
        }

        return $this->with($this->status, $this->cost, $this->steps, $at, $this->reason);
    }

    /**
     * Record one model call.
     *
     * @throws InvalidRunTransitionException When the run is not running.
     */
    public function step(Money $cost, DateTimeImmutable $at): self
    {
        if ($this->status !== RunStatus::Running) {
            throw InvalidRunTransitionException::stepOutsideRunning($this->id, $this->status);
        }

        return $this->with($this->status, $this->cost->plus($cost), $this->steps + 1, $at, $this->reason);
    }

    /**
     * Copy the run with what changed, its identity and inputs kept.
     */
    private function with(RunStatus $status, Money $cost, int $steps, DateTimeImmutable $at, ?string $reason): self
    {
        return new self($this->id, $this->agentId, $this->trigger, $this->key, $this->inputs, $this->initiatedBy, $status, $cost, $steps, $this->queuedAt, $at, $reason, $this->revision, $this->dryRun, $this->delegated);
    }
}
