<?php

declare(strict_types=1);

namespace Pollora\Adi\Infrastructure\Pricing;

use Pollora\Adi\Domain\Model\ModelPrice;
use Pollora\Adi\Domain\Model\ModelRef;
use Pollora\Adi\Domain\Money;
use Pollora\Adi\Domain\Port\PricingSource;

/**
 * Prices written in the configuration of the project, per million tokens.
 */
final class ConfiguredPricingSource implements PricingSource
{
    /**
     * @param  array<string, array{input: float|int, output: float|int, cached_input?: float|int}>  $prices  Keyed by `provider/model`.
     */
    public function __construct(private readonly array $prices) {}

    /**
     * {@inheritDoc}
     */
    public function priceOf(ModelRef $model): ?ModelPrice
    {
        $price = $this->prices[$model->provider.'/'.$model->model] ?? null;

        if ($price === null) {
            return null;
        }

        return new ModelPrice(
            Money::of($price['input']),
            Money::of($price['output']),
            isset($price['cached_input']) ? Money::of($price['cached_input']) : null,
        );
    }
}
