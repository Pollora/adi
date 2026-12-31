<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Insights;

/**
 * How one model did for one agent over a period.
 */
final readonly class ModelFigures
{
    /**
     * @param  string  $model  As written in the settings: provider/model.
     * @param  int  $runs  Runs this model answered last.
     * @param  int  $calls  Calls made to it, failed ones included.
     * @param  int  $decisions  Approvals a person decided for a call it asked for.
     * @param  int  $approved  Of those, approved as asked: one edited first does not count.
     * @param  int  $cost  Total cost of its runs, in micros.
     * @param  int  $seconds  Total time its runs were at work, waits left out.
     */
    public function __construct(
        public string $agentId,
        public string $model,
        public int $runs = 0,
        public int $calls = 0,
        public int $failedCalls = 0,
        public int $decisions = 0,
        public int $approved = 0,
        public int $cost = 0,
        public int $seconds = 0,
    ) {}

    public function plus(int $runs = 0, int $calls = 0, int $failedCalls = 0, int $decisions = 0, int $approved = 0, int $cost = 0, int $seconds = 0): self
    {
        return new self($this->agentId, $this->model, $this->runs + $runs, $this->calls + $calls, $this->failedCalls + $failedCalls, $this->decisions + $decisions, $this->approved + $approved, $this->cost + $cost, $this->seconds + $seconds);
    }
}
