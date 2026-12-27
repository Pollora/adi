<?php

declare(strict_types=1);

use Pollora\Adi\Domain\Budget\CostEstimator;
use Pollora\Adi\Domain\Exception\UnpricedModelException;
use Pollora\Adi\Domain\Model\ModelRef;
use Pollora\Adi\Domain\Model\ModelRequest;
use Pollora\Adi\Infrastructure\Pricing\ConfiguredPricingSource;

function estimateRequest(string $instructions = '', int $maxOutputTokens = 1000): ModelRequest
{
    return new ModelRequest(new ModelRef('acme', 'large'), $instructions, [], $maxOutputTokens, 30);
}

beforeEach(function (): void {
    $this->estimator = new CostEstimator(new ConfiguredPricingSource(['acme/large' => ['input' => 2, 'output' => 10]]));
});

it('counts the answer as long as allowed, and the prompt at two bytes a token', function (): void {
    $empty = $this->estimator->estimate(estimateRequest())->micros;
    $long = $this->estimator->estimate(estimateRequest(str_repeat('a', 2000)))->micros;

    expect($empty)->toBeGreaterThanOrEqual(10_000)->toBeLessThan(10_200)
        // 1000 more input tokens at 2 per million.
        ->and($long - $empty)->toBe(2000);
});

it('refuses a model without a price', function (): void {
    $estimator = new CostEstimator(new ConfiguredPricingSource([]));

    expect(fn () => $estimator->estimate(estimateRequest()))->toThrow(UnpricedModelException::class, 'acme/large');
});
