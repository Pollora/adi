<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Exception;

use InvalidArgumentException;

/**
 * Thrown when an amount cannot be a cost or a budget.
 */
final class InvalidMoneyException extends InvalidArgumentException
{
    /**
     * Costs and budgets only go up from zero.
     */
    public static function negative(int $micros): self
    {
        return new self(sprintf('An amount cannot be negative (%d micros).', $micros));
    }

    /**
     * Infinity and NaN cannot be compared with a budget.
     */
    public static function notFinite(): self
    {
        return new self('An amount must be a finite number.');
    }
}
