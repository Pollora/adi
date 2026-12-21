<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Model;

use Pollora\Adi\Domain\Exception\InvalidTokenUsageException;

/**
 * Tokens of one model call.
 */
final readonly class TokenUsage
{
    /**
     * @param  int  $input  Every input token, cached ones included.
     * @param  int  $output  Every output token, reasoning included.
     * @param  int|null  $cachedInput  The part of the input read from the provider's cache;
     *                                 null when the client does not report it.
     *
     * @throws InvalidTokenUsageException When the counts contradict each other.
     */
    public function __construct(
        public int $input,
        public int $output,
        public ?int $cachedInput = null,
    ) {
        if ($input < 0 || $output < 0 || ($cachedInput !== null && ($cachedInput < 0 || $cachedInput > $input))) {
            throw InvalidTokenUsageException::inconsistent($input, $output, $cachedInput);
        }
    }
}
