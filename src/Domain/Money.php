<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain;

use Pollora\Adi\Domain\Exception\InvalidMoneyException;

/**
 * An amount in the site's budget currency, held in millionths of a unit.
 *
 * A single model call often costs less than a cent, and budgets add up
 * thousands of them: floats would drift, and cents would round to zero.
 */
final readonly class Money
{
    private const int MICROS_PER_UNIT = 1_000_000;

    private function __construct(public int $micros)
    {
        if ($micros < 0) {
            throw InvalidMoneyException::negative($micros);
        }
    }

    public static function zero(): self
    {
        return new self(0);
    }

    public static function micros(int $micros): self
    {
        return new self($micros);
    }

    /**
     * For amounts a developer writes by hand, such as `0.10`.
     */
    public static function of(float|int $amount): self
    {
        if (is_float($amount) && ! is_finite($amount)) {
            throw InvalidMoneyException::notFinite();
        }

        return new self((int) round($amount * self::MICROS_PER_UNIT));
    }

    public function plus(self $other): self
    {
        return new self($this->micros + $other->micros);
    }

    /**
     * What is left after spending, never below zero.
     */
    public function minus(self $other): self
    {
        return new self(max(0, $this->micros - $other->micros));
    }

    public function isGreaterThan(self $other): bool
    {
        return $this->micros > $other->micros;
    }

    public function equals(self $other): bool
    {
        return $this->micros === $other->micros;
    }
}
