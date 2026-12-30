<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Port;

use Pollora\Adi\Domain\Budget\Spending;
use Pollora\Adi\Domain\Money;

/**
 * Reads the envelopes of the current month, for who follows the spending.
 */
interface BudgetReader
{
    public function site(): Spending;

    public function agent(string $agentId): Spending;

    /** What all agents together may spend in a month; null when there is no cap. */
    public function siteCap(): ?Money;
}
