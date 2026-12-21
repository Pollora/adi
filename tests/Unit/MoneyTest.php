<?php

declare(strict_types=1);

use Pollora\Adi\Domain\Exception\InvalidMoneyException;
use Pollora\Adi\Domain\Money;

it('holds an amount without losing fractions of a cent', function (): void {
    expect(Money::of(0.000003)->micros)->toBe(3);
});

it('adds up small amounts without drifting', function (): void {
    $total = Money::zero();

    for ($i = 0; $i < 10; $i++) {
        $total = $total->plus(Money::of(0.1));
    }

    expect($total->equals(Money::of(1)))->toBeTrue();
});

it('never goes below zero when spending', function (): void {
    expect(Money::of(1)->minus(Money::of(2))->micros)->toBe(0);
});

it('leaves the difference when spending', function (): void {
    expect(Money::of(3)->minus(Money::of(2))->micros)->toBe(1_000_000);
});

it('is not greater than an equal amount', function (): void {
    expect(Money::of(1)->isGreaterThan(Money::of(1)))->toBeFalse();
});

it('refuses a negative amount', function (): void {
    expect(fn (): Money => Money::micros(-1))->toThrow(InvalidMoneyException::class);
});

it('refuses an amount that is not a number', function (float $amount): void {
    expect(fn (): Money => Money::of($amount))->toThrow(InvalidMoneyException::class);
})->with([[NAN], [INF]]);
