<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Budget;

use Pollora\Adi\Domain\Model\ModelPrice;
use Pollora\Adi\Domain\Money;

/**
 * What the admin set on budgets and prices. Null, or a model left out, is not set.
 */
final readonly class BudgetSettings
{
    /**
     * @param  Money|null  $siteMonthly  What all agents together may spend in a month.
     * @param  int|null  $alertPercent  The share of a cap from which it is said to be nearly spent, from 1 to 100.
     * @param  array<string, ModelPrice>  $prices  Keyed by `provider/model`.
     * @param  Money|null  $delegatedMonthly  What the work asked by outside assistants may spend in a month.
     */
    public function __construct(
        public ?Money $siteMonthly = null,
        public ?int $alertPercent = null,
        public array $prices = [],
        public ?Money $delegatedMonthly = null,
    ) {}

    public function isEmpty(): bool
    {
        return ! $this->siteMonthly instanceof Money && $this->alertPercent === null && $this->prices === [] && ! $this->delegatedMonthly instanceof Money;
    }
}
