<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Agent;

/**
 * Which tool calls wait for a human, beyond those that always do.
 *
 * @see Policy::requiresApproval()
 */
enum ApprovalRequirement: string
{
    /** Only what every agent must ask for: destructive calls and calls of unknown effect. */
    case Minimum = 'minimum';

    /** Every call that writes. */
    case Writes = 'writes';
}
