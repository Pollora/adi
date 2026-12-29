<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Exception;

use RuntimeException;

/**
 * A changeset that cannot be applied: nothing was written.
 */
final class ChangesetException extends RuntimeException
{
    public static function notEnded(string $runId): self
    {
        return new self(sprintf('Run "%s" did not complete: what it proposed cannot be applied.', $runId));
    }

    public static function nothingProposed(string $runId): self
    {
        return new self(sprintf('Run "%s" proposes nothing left to apply.', $runId));
    }

    public static function underway(string $runId): self
    {
        return new self(sprintf('A change of run "%s" is being applied, or its outcome is unknown: nothing else is applied.', $runId));
    }

    public static function expired(string $runId): self
    {
        return new self(sprintf('What run "%s" proposed is too old to be applied: simulate it again.', $runId));
    }

    public static function refused(string $runId, string $ability, string $why): self
    {
        return new self(sprintf('Run "%s" cannot be applied, at "%s": %s', $runId, $ability, $why));
    }
}
