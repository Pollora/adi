<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Evaluation;

/**
 * How an answer did on one expectation.
 */
final readonly class CheckResult
{
    /**
     * @param  float  $score  From 0 to 1.
     */
    public function __construct(public string $label, public bool $passed, public float $score) {}

    public static function of(string $label, bool $passed): self
    {
        return new self($label, $passed, $passed ? 1.0 : 0.0);
    }
}
