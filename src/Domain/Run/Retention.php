<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Run;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * How long what a run handled is kept: its inputs, its conversation, what its
 * calls were given and answered. Its facts stay: status, cost, tokens, who
 * decided what. Changesets are kept longer, to undo what was done.
 */
final readonly class Retention
{
    /**
     * @param  int  $days  Days after a run ended. 0 erases at the next purge.
     * @param  bool  $redacted  For a site that handles personal data: the journal is never given
     *                          content, and what the run needed is erased as soon as it ended.
     * @param  int  $changesetDays  Days the changesets are kept after a run ended. A redacted
     *                              site keeps them no longer than the rest, and cannot undo.
     * @param  int  $pendingDays  Days what a dry run proposed can be applied, on a redacted
     *                            site too: its content is kept that long.
     *
     * @throws InvalidArgumentException When a duration is negative, or the last one is 0.
     */
    public function __construct(public int $days = 30, public bool $redacted = false, public int $changesetDays = 90, public int $pendingDays = 7)
    {
        if ($days < 0 || $changesetDays < 0 || $pendingDays < 1) {
            throw new InvalidArgumentException('A retention cannot be negative.');
        }
    }

    /**
     * Runs ended up to this moment lose their content.
     */
    public function cutoff(DateTimeImmutable $now): DateTimeImmutable
    {
        return $this->redacted ? $now : $now->modify("-{$this->days} days");
    }

    /**
     * Runs ended up to this moment lose the content of their changesets.
     */
    public function changesetCutoff(DateTimeImmutable $now): DateTimeImmutable
    {
        return $this->redacted ? $now : $now->modify("-{$this->changesetDays} days");
    }

    /**
     * Changes proposed up to this moment can no longer be applied.
     */
    public function pendingCutoff(DateTimeImmutable $now): DateTimeImmutable
    {
        return $now->modify("-{$this->pendingDays} days");
    }
}
