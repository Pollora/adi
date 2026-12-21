<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Model;

use Pollora\Adi\Domain\Money;

/**
 * What a model costs, per million tokens.
 */
final readonly class ModelPrice
{
    private const int TOKENS_PER_PRICE = 1_000_000;

    /**
     * @param  Money|null  $cachedInput  Price of cached input; the input price when null.
     */
    public function __construct(
        public Money $input,
        public Money $output,
        public ?Money $cachedInput = null,
    ) {}

    /**
     * Cost of a call, rounded up so that a budget is never overspent by rounding.
     */
    public function costOf(TokenUsage $usage): Money
    {
        $cached = $usage->cachedInput ?? 0;

        $total = ($usage->input - $cached) * $this->input->micros
            + $cached * ($this->cachedInput ?? $this->input)->micros
            + $usage->output * $this->output->micros;

        return Money::micros(intdiv($total + self::TOKENS_PER_PRICE - 1, self::TOKENS_PER_PRICE));
    }
}
