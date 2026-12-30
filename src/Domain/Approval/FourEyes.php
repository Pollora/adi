<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Approval;

use Pollora\Adi\Domain\Run\Run;

/**
 * Whoever asked for a run does not approve it, when a site asks for two people.
 */
final class FourEyes
{
    public static function forbids(bool $required, Run $run, int $userId): bool
    {
        return $required && $run->initiatedBy === $userId;
    }
}
