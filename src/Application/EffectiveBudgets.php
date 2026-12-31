<?php

declare(strict_types=1);

namespace Pollora\Adi\Application;

use Pollora\Adi\Domain\Budget\BudgetSettings;
use Pollora\Adi\Domain\Exception\InvalidBudgetSettingsException;
use Pollora\Adi\Domain\Model\ModelPrice;
use Pollora\Adi\Domain\Model\ModelRef;
use Pollora\Adi\Domain\Money;
use Pollora\Adi\Domain\Port\BudgetSettingsStore;
use Pollora\Adi\Domain\Port\PricingSource;

/**
 * The budgets and prices that apply: what the code sets, and for the rest what the
 * admin set. Read from the store each time, so that a change applies at once.
 *
 * Saved settings that cannot be read spend nothing: no cap is never the answer.
 */
final readonly class EffectiveBudgets implements PricingSource
{
    /** The share of a cap from which it is nearly spent, unless the admin chose one. */
    public const int ALERT_PERCENT = 80;

    /**
     * @param  Money|null  $codeSiteMonthly  The cap the code sets; the admin's applies when null.
     * @param  PricingSource  $codePrices  The prices the code knows; the admin's apply to the other models.
     */
    public function __construct(
        private BudgetSettingsStore $store,
        private PricingSource $codePrices,
        private ?Money $codeSiteMonthly = null,
    ) {}

    /**
     * What all agents together may spend in a month; null when there is no cap.
     */
    public function siteCap(): ?Money
    {
        if ($this->codeSiteMonthly instanceof Money) {
            return $this->codeSiteMonthly;
        }

        $saved = $this->saved();

        return $saved instanceof BudgetSettings ? $saved->siteMonthly : Money::zero();
    }

    /**
     * What the work asked by outside assistants may spend in a month, within the other
     * caps; null when it has no cap of its own.
     */
    public function delegatedCap(): ?Money
    {
        $saved = $this->saved();

        return $saved instanceof BudgetSettings ? $saved->delegatedMonthly : Money::zero();
    }

    public function capSetInCode(): ?Money
    {
        return $this->codeSiteMonthly;
    }

    public function alertPercent(): int
    {
        return $this->saved()->alertPercent ?? self::ALERT_PERCENT;
    }

    /**
     * {@inheritDoc}
     */
    public function priceOf(ModelRef $model): ?ModelPrice
    {
        return $this->codePriceOf($model) ?? $this->saved()?->prices[$model->provider.'/'.$model->model] ?? null;
    }

    public function codePriceOf(ModelRef $model): ?ModelPrice
    {
        return $this->codePrices->priceOf($model);
    }

    /**
     * Null when what was saved cannot be read.
     */
    public function saved(): ?BudgetSettings
    {
        try {
            return $this->store->read();
        } catch (InvalidBudgetSettingsException) {
            return null;
        }
    }
}
