<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Exception;

use Pollora\Adi\Domain\Money;
use RuntimeException;

final class BudgetExceededException extends RuntimeException
{
    public static function for(string $runId, Money $asked, Money $left): self
    {
        return new self(sprintf('Run "%s" needs %d micros and %d are left.', $runId, $asked->micros, $left->micros));
    }
}
