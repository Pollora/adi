<?php

declare(strict_types=1);

namespace Pollora\Adi\Infrastructure\WordPress;

use DateTimeImmutable;
use DateTimeZone;
use Pollora\Adi\Domain\Budget\BudgetSettings;
use Pollora\Adi\Domain\Exception\InvalidBudgetSettingsException;
use Pollora\Adi\Domain\Model\ModelPrice;
use Pollora\Adi\Domain\Money;
use Pollora\Adi\Domain\Port\BudgetSettingsStore;
use wpdb;

/**
 * One option. Read from the database each time and past the object cache, so that a
 * database that does not answer is not taken for "no cap". A ledger takes the cap
 * when it is built: a run already at work keeps the one it started with.
 */
final readonly class WpdbBudgetSettingsStore implements BudgetSettingsStore
{
    public const string OPTION = 'adi_budget_settings';

    public function __construct(private wpdb $database) {}

    /**
     * {@inheritDoc}
     */
    public function read(): BudgetSettings
    {
        $stored = $this->database->get_var($this->database->prepare(
            'SELECT option_value FROM %i WHERE option_name = %s',
            $this->database->options,
            self::OPTION,
        ));

        if ($this->database->last_error !== '') {
            throw InvalidBudgetSettingsException::unreadable();
        }

        if ($stored === null) {
            return new BudgetSettings;
        }

        $data = json_decode($stored, true);

        if (! is_array($data)) {
            throw InvalidBudgetSettingsException::unreadable();
        }

        $alert = $data['alert'] ?? null;
        $prices = $data['prices'] ?? [];

        if (($alert !== null && (! is_int($alert) || $alert < 1 || $alert > 100)) || ! is_array($prices)) {
            throw InvalidBudgetSettingsException::unreadable();
        }

        $read = [];

        foreach ($prices as $name => $price) {
            if (! is_array($price)) {
                throw InvalidBudgetSettingsException::unreadable();
            }

            $read[(string) $name] = new ModelPrice(
                $this->money($price['input'] ?? null) ?? throw InvalidBudgetSettingsException::unreadable(),
                $this->money($price['output'] ?? null) ?? throw InvalidBudgetSettingsException::unreadable(),
                $this->money($price['cached_input'] ?? null),
            );
        }

        return new BudgetSettings($this->money($data['site'] ?? null), $alert, $read, $this->money($data['delegated'] ?? null));
    }

    /**
     * {@inheritDoc}
     */
    public function save(BudgetSettings $settings, int $userId): void
    {
        $written = $settings->isEmpty()
            ? $this->database->delete($this->database->options, ['option_name' => self::OPTION])
            : $this->database->replace($this->database->options, ['option_name' => self::OPTION, 'autoload' => 'off', 'option_value' => Json::encode([
                'site' => $settings->siteMonthly?->micros,
                'delegated' => $settings->delegatedMonthly?->micros,
                'alert' => $settings->alertPercent,
                'prices' => array_map(static fn (ModelPrice $price): array => [
                    'input' => $price->input->micros,
                    'output' => $price->output->micros,
                    'cached_input' => $price->cachedInput?->micros,
                ], $settings->prices),
                'by' => $userId,
                'at' => (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format(DATE_ATOM),
            ])]);

        if ($written === false) {
            throw InvalidBudgetSettingsException::unsaved();
        }
    }

    private function money(mixed $micros): ?Money
    {
        if ($micros !== null && (! is_int($micros) || $micros < 0)) {
            throw InvalidBudgetSettingsException::unreadable();
        }

        return $micros === null ? null : Money::micros($micros);
    }
}
