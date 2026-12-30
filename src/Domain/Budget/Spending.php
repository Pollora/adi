<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Budget;

use Pollora\Adi\Domain\Money;

/**
 * What a budget envelope holds: what was spent, and what is set aside for calls on
 * their way.
 */
final readonly class Spending
{
    public function __construct(
        public Money $spent,
        public Money $reserved,
    ) {}
}
