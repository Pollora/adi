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
     * @param  list<Unrestored>  $unrestored  What the undo leaves as it is, because it cannot be put back.
     * @param  list<Unrestored>  $conflicts  What changed since the run. When there is one before the
     *                                       first write, nothing is written.
     * @param  string|null  $error  Why it stopped part way; undoing again carries on from there.
     */
    public function __construct(
        public int $restored,
        public array $unrestored = [],
        public array $conflicts = [],
        public ?string $error = null,
    ) {}

    /**
     * Whether everything the run wrote is as it was before.
     */
    public function complete(): bool
    {
        return $this->unrestored === [] && $this->conflicts === [] && $this->error === null;
    }
}
