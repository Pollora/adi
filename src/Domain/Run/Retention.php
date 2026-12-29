<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Run;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * How long what a run handled is kept: its inputs, its conversation, what its
 * calls were given and answered. Its facts stay: status, cost, tokens, who
 * decided what.
 */
final readonly class Retention
{
    /**
     * @param  int  $days  Days after a run ended. 0 erases at the next purge.
     * @param  bool  $redacted  For a site that handles personal data: the journal is never given
     *                          content, and what the run needed is erased as soon as it ended.
     *
     * @throws InvalidArgumentException When the days are negative.
     */
    public function __construct(public int $days = 30, public bool $redacted = false)
    {
        if ($days < 0) {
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
}
