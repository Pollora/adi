<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Change;

/**
 * How applying a changeset went.
 */
final readonly class Application
{
    /**
     * @param  int  $applied  Calls made, out of $calls.
     * @param  string|null  $error  Why it stopped; null when every call was made. What the calls
     *                              before it wrote stays written.
     */
    public function __construct(public int $applied, public int $calls, public ?string $error = null) {}

    public function complete(): bool
    {
        return $this->error === null;
    }
}
