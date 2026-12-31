<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Port;

use Pollora\Adi\Domain\Budget\Spending;
use Pollora\Adi\Domain\Money;

/**
 * Reads the envelope of the work asked by outside assistants, for the current month.
 */
interface DelegatedBudgetReader
{
    public function delegated(): Spending;

    /** What that work may spend in a month; null when it has no cap of its own. */
    public function delegatedCap(): ?Money;
}
