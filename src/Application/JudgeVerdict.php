<?php

declare(strict_types=1);

namespace Pollora\Adi\Application;

/**
 * The shape of what a judge answers.
 */
final class JudgeVerdict
{
    /** From 0 (no criterion met) to 1 (all met). */
    public float $score;

    /** In one sentence. */
    public string $reason;
}
