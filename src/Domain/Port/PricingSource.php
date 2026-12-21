<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Port;

use Pollora\Adi\Domain\Model\ModelPrice;
use Pollora\Adi\Domain\Model\ModelRef;

/**
 * Knows what models cost.
 */
interface PricingSource
{
    /**
     * @return ModelPrice|null Null when the price is unknown, which is not the same as free.
     */
    public function priceOf(ModelRef $model): ?ModelPrice;
}
