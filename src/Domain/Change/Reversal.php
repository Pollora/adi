<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Change;

/**
 * How undoing a run went.
 */
final readonly class Reversal
{
    /**
     * @param  int  $restored  Changes written back.
     * @param  list<Unrestored>  $unrestored  What could not be put back, or does not read as before once written.
     * @param  list<Unrestored>  $conflicts  What changed since the run. When there is one before the
     *                                       first write, nothing is written.
     */
    public function __construct(
        public int $restored,
        public array $unrestored = [],
        public array $conflicts = [],
    ) {}

    /**
     * Whether everything the run wrote is as it was before.
     */
    public function complete(): bool
    {
        return $this->unrestored === [] && $this->conflicts === [];
    }
}
