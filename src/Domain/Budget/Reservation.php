<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Budget;

use Pollora\Adi\Domain\Money;

/**
 * An amount set aside for a run before a model is called.
 */
final readonly class Reservation
{
    /**
     * The id is what the ledger needs to debit or release the amount.
     */
    public function __construct(
        public string $id,
        public string $runId,
        public Money $amount,
    ) {}
}
