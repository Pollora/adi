<?php

declare(strict_types=1);

namespace Pollora\Adi\Infrastructure\Missions;

use RuntimeException;

/**
 * Thrown when a workflow record cannot be read back: written under other salts, by
 * another version of the engine, or not by this site.
 *
 * @internal
 */
final class UnreadableWorkflowException extends RuntimeException
{
    public static function record(): self
    {
        return new self('A workflow record is not one this site can read.');
    }
}
