<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Budget;

use Pollora\Adi\Domain\Model\ModelRef;
use Pollora\Adi\Domain\Money;

/**
 * What can be said of the cost of a task before it runs. A run makes as many calls as
 * it needs: the price of one, what a run may spend and what past runs did spend.
 */
final readonly class TaskEstimate
{
    /**
     * @param  ModelRef|null  $model  The model that would be asked first; null when none can be.
     * @param  Money|null  $call  The most one call to it may cost.
     * @param  Money|null  $cap  What a run of the agent may spend.
     * @param  Money|null  $average  What its last completed runs cost.
     */
    public function __construct(
        public ?ModelRef $model,
        public ?Money $call,
        public ?Money $cap,
        public ?Money $average,
    ) {}
}
