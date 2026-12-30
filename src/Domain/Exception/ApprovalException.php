<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Exception;

use RuntimeException;

/**
 * A decision that cannot be taken.
 */
final class ApprovalException extends RuntimeException
{
    private function __construct(string $message, public readonly bool $forbidden = false)
    {
        parent::__construct($message);
    }

    public static function unknown(string $id): self
    {
        return new self(sprintf('There is no approval request "%s".', $id));
    }

    public static function notAPerson(int $userId): self
    {
        return new self(sprintf('User %d cannot decide: a decision is taken by a person.', $userId), true);
    }

    public static function notAllowed(int $userId): self
    {
        return new self(sprintf('User %d has no right to decide what an agent asks.', $userId), true);
    }

    public static function ownRequest(int $userId): self
    {
        return new self(sprintf('User %d asked for this run: another person has to approve it.', $userId), true);
    }

    public static function runNotWaiting(string $runId): self
    {
        return new self(sprintf('Run "%s" no longer waits for a decision.', $runId));
    }

    public static function runNotCancellable(string $runId): self
    {
        return new self(sprintf('Run "%s" cannot be cancelled: it is over, unknown, or changing.', $runId));
    }

    public static function alreadyDecided(string $id): self
    {
        return new self(sprintf('Approval request "%s" was already decided.', $id));
    }

    public static function cannotEdit(): self
    {
        return new self('This site cannot check changed arguments: approve the call as asked, or refuse it.');
    }

    public static function invalidEdit(string $why): self
    {
        return new self(sprintf('The changed arguments cannot be approved. %s', $why));
    }
}
