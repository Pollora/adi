<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Exception;

use InvalidArgumentException;

/**
 * Thrown when a client reports token counts that cannot be true.
 */
final class InvalidTokenUsageException extends InvalidArgumentException
{
    /**
     * A count is negative, or more input was cached than was sent.
     */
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
