<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Evaluation;

use DateTimeImmutable;

/**
 * How one model did on one dataset. No answer is kept.
 */
final readonly class EvaluationReport
{
    /**
     * @param  int  $cases  Cases of the dataset.
     * @param  int  $ran  Cases that got to an end; the others were not run.
     * @param  float  $score  Mean over the cases that ran, from 0 to 1.
     * @param  int  $cost  In micros, judge included.
     * @param  int  $seconds  Time the cases that ran took.
     * @param  string  $stopped  Why cases were not run; empty when all were.
     */
    public function __construct(
        public string $agentId,
        public string $dataset,
        public string $model,
        public int $cases,
        public int $ran,
        public int $passed,
        public float $score,
        public int $cost,
        public int $seconds,
        public DateTimeImmutable $at,
        public string $stopped = '',
    ) {}
}
