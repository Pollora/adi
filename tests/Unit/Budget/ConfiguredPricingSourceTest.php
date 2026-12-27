<?php

declare(strict_types=1);

use Pollora\Adi\Domain\Model\ModelRef;
use Pollora\Adi\Domain\Model\TokenUsage;
use Pollora\Adi\Infrastructure\Pricing\ConfiguredPricingSource;

it('prices the models the project configured, and no other', function (): void {
    $prices = new ConfiguredPricingSource([
        'acme/large' => ['input' => 3, 'output' => 15, 'cached_input' => 0.3],
        'acme/small' => ['input' => 1, 'output' => 5],
    ]);
    $usage = new TokenUsage(1_000_000, 0, 1_000_000);

    expect($prices->priceOf(new ModelRef('acme', 'large'))?->costOf($usage)->micros)->toBe(300_000)
        ->and($prices->priceOf(new ModelRef('acme', 'small'))?->costOf($usage)->micros)->toBe(1_000_000)
        ->and($prices->priceOf(new ModelRef('other', 'large')))->toBeNull();
});
