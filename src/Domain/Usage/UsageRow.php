<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Usage;

/**
 * What one agent did over a period, inside one mission or outside any.
 *
 * Dry runs and evaluations were billed but are not work done: only their cost is
 * kept, apart.
 */
final readonly class UsageRow
{
    /**
     * @param  string  $mission  Id of the mission; empty outside one.
     * @param  int  $runs  Real runs started in the period.
     * @param  int  $completed  Of those, ended well.
     * @param  int  $failed  Of those, failed or timed out.
     * @param  int  $finished  Of those, over, whatever way.
     * @param  int  $decisions  Approvals a person decided for them.
     * @param  int  $approved  Of those, approved as proposed: one edited first does not count.
     * @param  int  $cost  Of the real runs, in micros.
     * @param  int  $testCost  Of dry runs and evaluations, in micros.
     */
    public function __construct(
        public string $agentId,
        public string $mission = '',
        public int $runs = 0,
        public int $completed = 0,
        public int $failed = 0,
        public int $finished = 0,
        public int $decisions = 0,
        public int $approved = 0,
        public int $cost = 0,
        public int $testCost = 0,
    ) {}

    public function plus(int $runs = 0, int $completed = 0, int $failed = 0, int $finished = 0, int $decisions = 0, int $approved = 0, int $cost = 0, int $testCost = 0): self
    {
        return new self($this->agentId, $this->mission, $this->runs + $runs, $this->completed + $completed, $this->failed + $failed, $this->finished + $finished, $this->decisions + $decisions, $this->approved + $approved, $this->cost + $cost, $this->testCost + $testCost);
    }
}
