<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Exception;

use InvalidArgumentException;

final class InvalidTokenUsageException extends InvalidArgumentException
{
    public static function inconsistent(int $input, int $output, ?int $cachedInput): self
    {
        return new self(sprintf(
            'Token usage is inconsistent: %d input, %d output, %s cached input.',
            $input,
            $output,
            $cachedInput ?? 'unknown',
        ));
    }
}
