<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Port;

use Pollora\Adi\Domain\Budget\BudgetSettings;
use Pollora\Adi\Domain\Exception\InvalidBudgetSettingsException;

/**
 * Keeps what the admin set on budgets and prices.
 */
interface BudgetSettingsStore
{
    /**
     * @throws InvalidBudgetSettingsException When what was kept cannot be read.
     */
    public function read(): BudgetSettings;

    /**
     * @param  int  $userId  Who changed them.
     *
     * @throws InvalidBudgetSettingsException When they cannot be kept.
     */
    public function save(BudgetSettings $settings, int $userId): void;
}
