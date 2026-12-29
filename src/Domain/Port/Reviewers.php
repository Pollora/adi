<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Port;

/**
 * Who may be named as the author of a decision.
 *
 * Whether that person has the right to decide is for the caller to check.
 */
interface Reviewers
{
    /**
     * Whether this is a person: a user who exists and runs no agent.
     */
    public function isPerson(int $userId): bool;
}
