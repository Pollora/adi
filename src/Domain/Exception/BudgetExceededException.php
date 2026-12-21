<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Exception;

use Pollora\Adi\Domain\Money;
use RuntimeException;

/**
 * Thrown when an envelope the run draws from cannot cover the next call.
 */
final class BudgetExceededException extends RuntimeException
{
    /**
     * Names what was asked and what is left, to tell a small overrun from an empty envelope.
     */
    public static function for(string $runId, Money $asked, Money $left): self
    {
        return new self(sprintf('Run "%s" needs %d micros and %d are left.', $runId, $asked->micros, $left->micros));
    }
}
