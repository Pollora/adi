<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Exception;

use RuntimeException;

/**
 * A decision that cannot be taken.
 */
final class ApprovalException extends RuntimeException
{
    public static function unknown(string $id): self
    {
        return new self(sprintf('There is no approval request "%s".', $id));
    }

    public static function notAPerson(int $userId): self
    {
        return new self(sprintf('User %d cannot decide: a decision is taken by a person.', $userId));
    }

    public static function runNotWaiting(string $runId): self
    {
        return new self(sprintf('Run "%s" no longer waits for a decision.', $runId));
    }

    public static function alreadyDecided(string $id): self
    {
        return new self(sprintf('Approval request "%s" was already decided.', $id));
    }
}
