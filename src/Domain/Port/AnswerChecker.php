<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Port;

use Pollora\Adi\Domain\Evaluation\CheckResult;
use Pollora\Adi\Domain\Evaluation\Expectation;
use Pollora\Adi\Domain\Evaluation\Outcome;

/**
 * Checks an answer against one expectation that needs no model.
 */
interface AnswerChecker
{
    public function check(Expectation $expectation, Outcome $outcome): CheckResult;
}
