<?php

declare(strict_types=1);

use Pollora\Adi\Application\ChangeBudgets;
use Pollora\Adi\Application\EffectiveBudgets;
use Pollora\Adi\Domain\Budget\BudgetSettings;
use Pollora\Adi\Domain\Exception\InvalidBudgetSettingsException;
use Pollora\Adi\Domain\Model\ModelPrice;
use Pollora\Adi\Domain\Model\ModelRef;
use Pollora\Adi\Domain\Money;
use Pollora\Adi\Domain\Port\BudgetSettingsStore;
use Pollora\Adi\Infrastructure\Pricing\ConfiguredPricingSource;

beforeEach(function (): void {
    $this->store = new class implements BudgetSettingsStore
    {
        public BudgetSettings $kept;

        public bool $broken = false;

        public function __construct()
        {
            $this->kept = new BudgetSettings;
        }

        public function read(): BudgetSettings
        {
            return $this->broken ? throw InvalidBudgetSettingsException::unreadable() : $this->kept;
        }

        public function save(BudgetSettings $settings, int $userId): void
        {
            $this->kept = $settings;
            $this->broken = false;
        }
    };
    $this->code = new ConfiguredPricingSource(['p/known' => ['input' => 2, 'output' => 4]]);
    $this->budgets = fn (?Money $cap = null): EffectiveBudgets => new EffectiveBudgets($this->store, $this->code, $cap);
    $this->change = fn (array $changes, ?Money $cap = null, bool $startOver = false): BudgetSettings => (new ChangeBudgets(($this->budgets)($cap), $this->store))->change($changes, 1, $startOver);
    $this->price = new ModelPrice(Money::of(1), Money::of(5));
});

it('has no cap and the usual threshold until the admin chooses', function (): void {
    expect(($this->budgets)()->siteCap())->toBeNull()
        ->and(($this->budgets)()->alertPercent())->toBe(80);
});

it('applies the cap, the threshold and the price the admin set, at once', function (): void {
    $budgets = ($this->budgets)();

    ($this->change)(['site_monthly' => Money::of(50), 'alert_percent' => 60, 'prices' => ['p/new' => $this->price]]);

    expect($budgets->siteCap()?->micros)->toBe(50_000_000)
        ->and($budgets->alertPercent())->toBe(60)
        ->and($budgets->priceOf(new ModelRef('p', 'new'))?->output->micros)->toBe(5_000_000)
        ->and($budgets->priceOf(new ModelRef('p', 'other')))->toBeNull();
});

it('changes only what is named, and removes on null', function (): void {
    ($this->change)(['site_monthly' => Money::of(50), 'prices' => ['p/new' => $this->price]]);
    ($this->change)(['alert_percent' => 90]);

    expect($this->store->kept->siteMonthly?->micros)->toBe(50_000_000)
        ->and($this->store->kept->prices)->toHaveKey('p/new');

    ($this->change)(['site_monthly' => null, 'alert_percent' => null, 'prices' => ['p/new' => null]]);

    expect($this->store->kept->isEmpty())->toBeTrue();
});

it('keeps what the code sets, and refuses to change it', function (): void {
    $this->store->kept = new BudgetSettings(Money::of(999), prices: ['p/known' => $this->price]);

    expect(($this->budgets)(Money::of(10))->siteCap()?->micros)->toBe(10_000_000)
        ->and(($this->budgets)()->priceOf(new ModelRef('p', 'known'))?->input->micros)->toBe(2_000_000)
        ->and(fn () => ($this->change)(['site_monthly' => Money::of(20)], Money::of(10)))->toThrow(InvalidBudgetSettingsException::class)
        ->and(fn () => ($this->change)(['prices' => ['p/known' => $this->price]]))->toThrow(InvalidBudgetSettingsException::class);

    // What was saved under the code's value can still be dropped.
    ($this->change)(['prices' => ['p/known' => null]], Money::of(10));

    expect($this->store->kept->prices)->toBe([]);
});

it('spends nothing while what was saved cannot be read, unless the code sets the cap', function (): void {
    $this->store->broken = true;

    expect(($this->budgets)()->siteCap()?->micros)->toBe(0)
        ->and(($this->budgets)(Money::of(10))->siteCap()?->micros)->toBe(10_000_000)
        ->and(($this->budgets)()->priceOf(new ModelRef('p', 'new')))->toBeNull()
        ->and(fn () => ($this->change)(['alert_percent' => 90]))->toThrow(InvalidBudgetSettingsException::class);

    ($this->change)(['alert_percent' => 90], startOver: true);

    expect(($this->budgets)()->siteCap())->toBeNull();
});

it('refuses a threshold or a model that is none', function (array $changes): void {
    expect(fn () => ($this->change)($changes))->toThrow(InvalidBudgetSettingsException::class)
        ->and($this->store->kept->isEmpty())->toBeTrue();
})->with([
    'nothing to reach' => [['alert_percent' => 0]],
    'above the cap' => [['alert_percent' => 101]],
    'no provider' => [['prices' => ['model' => null]]],
]);
