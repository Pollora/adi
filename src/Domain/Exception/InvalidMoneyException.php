<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Exception;

use InvalidArgumentException;

final class InvalidMoneyException extends InvalidArgumentException
{
    public static function negative(int $micros): self
    {
        return new self(sprintf('An amount cannot be negative (%d micros).', $micros));
    }

    public static function notFinite(): self
    {
        return new self('An amount must be a finite number.');
    }
}
