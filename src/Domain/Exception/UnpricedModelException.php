<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Exception;

use Pollora\Adi\Domain\Model\ModelRef;
use RuntimeException;

/**
 * Thrown for a model with no known price: what cannot be estimated cannot be set aside, so it is not called.
 */
final class UnpricedModelException extends RuntimeException
{
    /**
     * With the model that was asked for.
     */
    public static function for(ModelRef $model): self
    {
        return new self(sprintf('No price is known for the model "%s/%s".', $model->provider, $model->model));
    }
}
