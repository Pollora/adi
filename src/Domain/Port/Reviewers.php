<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Port;

/**
 * Who may take a decision, and be named as its author.
 */
interface Reviewers
{
    /**
     * Whether this is a person: a user who exists and runs no agent.
     */
    public function isPerson(int $userId): bool;

    /**
     * Whether this person has the right to decide what an agent asks.
     */
    public function mayApprove(int $userId): bool;
}
