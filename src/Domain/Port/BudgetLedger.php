<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Port;

use Pollora\Adi\Domain\Agent\AgentBudget;
use Pollora\Adi\Domain\Budget\Reservation;
use Pollora\Adi\Domain\Exception\BudgetExceededException;
use Pollora\Adi\Domain\Money;
use Pollora\Adi\Domain\Run\Run;

/**
 * Keeps spending within budgets: reserve before a call, debit after it, release the rest.
 */
interface BudgetLedger
{
    /**
     * Set an amount aside on every envelope the run draws from, or on none.
     *
     * @throws BudgetExceededException
     */
    public function reserve(Run $run, AgentBudget $budget, Money $amount): Reservation;

    /**
     * Record what a call really cost, even above the reservation: the money is spent.
     */
    public function debit(Reservation $reservation, Money $cost): void;

    /**
     * Give back what was reserved and not spent. Releasing twice has no effect.
     */
    public function release(Reservation $reservation): void;
}
