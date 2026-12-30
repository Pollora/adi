<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Change;

/**
 * One change an undo did not put back, and why.
 */
final readonly class Unrestored
{
    /**
     * @param  string|null  $type  Null when nobody knows what the call changed.
     */
    public function __construct(
        public string $ability,
        public ?string $type,
        public ?string $objectId,
        public string $why,
    ) {}
}
