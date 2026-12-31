<?php

declare(strict_types=1);

namespace Pollora\Adi\Application;

use Pollora\Adi\Domain\Budget\BudgetSettings;
use Pollora\Adi\Domain\Exception\InvalidBudgetSettingsException;
use Pollora\Adi\Domain\Model\ModelPrice;
use Pollora\Adi\Domain\Model\ModelRef;
use Pollora\Adi\Domain\Money;
use Pollora\Adi\Domain\Port\BudgetSettingsStore;

/**
 * Changes the budgets and prices the admin may set. The caller has checked that this
 * person may.
 */
final readonly class ChangeBudgets
{
    public function __construct(
        private EffectiveBudgets $budgets,
        private BudgetSettingsStore $store,
    ) {}

    /**
     * Only what is named changes; null removes what the admin had set.
     *
     * @param  array{site_monthly?: Money|null, delegated_monthly?: Money|null, alert_percent?: int|null, prices?: array<string, ModelPrice|null>}  $changes
     * @param  bool  $startOver  Replace saved settings that cannot be read.
     *
     * @throws InvalidBudgetSettingsException When the code sets the value, or it is not one.
     */
    public function change(array $changes, int $userId, bool $startOver = false): BudgetSettings
    {
        try {
            $saved = $this->store->read();
        } catch (InvalidBudgetSettingsException $error) {
            $saved = $startOver ? new BudgetSettings : throw $error;
        }

        $cap = $saved->siteMonthly;
        $alert = $saved->alertPercent;
        $prices = $saved->prices;
        $delegated = array_key_exists('delegated_monthly', $changes) ? $changes['delegated_monthly'] : $saved->delegatedMonthly;

        if (array_key_exists('site_monthly', $changes)) {
            $cap = $changes['site_monthly'];

            if ($cap instanceof Money && $this->budgets->capSetInCode() instanceof Money) {
                throw InvalidBudgetSettingsException::setInCode('budget of the site');
            }
        }

        if (array_key_exists('alert_percent', $changes)) {
            $alert = $changes['alert_percent'];

            if ($alert !== null && ($alert < 1 || $alert > 100)) {
                throw InvalidBudgetSettingsException::alertOutOfRange();
            }
        }

        foreach ($changes['prices'] ?? [] as $name => $price) {
            if (preg_match('#^([^/]+)/(.+)\z#', $name, $parts) !== 1) {
                throw InvalidBudgetSettingsException::malformedModel($name);
            }

            if ($price === null) {
                unset($prices[$name]);

                continue;
            }

            if ($this->budgets->codePriceOf(new ModelRef($parts[1], $parts[2])) instanceof ModelPrice) {
                throw InvalidBudgetSettingsException::setInCode('price of "'.$name.'"');
            }

            $prices[$name] = $price;
        }

        $settings = new BudgetSettings($cap, $alert, $prices, $delegated);
        $this->store->save($settings, $userId);

        return $settings;
    }
}
