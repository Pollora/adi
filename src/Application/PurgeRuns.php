<?php

declare(strict_types=1);

namespace Pollora\Adi\Application;

use Closure;
use DateTimeImmutable;
use Pollora\Adi\Domain\Port\RunContent;
use Pollora\Adi\Domain\Run\Retention;

/**
 * Erases what ended runs are no longer meant to keep.
 */
final readonly class PurgeRuns
{
    /** Erased of each kind in one pass. */
    private const int BATCH = 200;

    /** Passes of one purge: a backlog is worked through over several, without holding a worker. */
    private const int PASSES = 10;

    /** @var Closure(): DateTimeImmutable */
    private Closure $now;

    /**
     * @param  (Closure(): DateTimeImmutable)|null  $now  The clock.
     */
    public function __construct(
        private RunContent $content,
        private Retention $retention = new Retention,
        ?Closure $now = null,
    ) {
        $this->now = $now ?? static fn (): DateTimeImmutable => new DateTimeImmutable;
    }

    /**
     * One purge.
     */
    public function purge(): void
    {
        $endedBefore = $this->retention->cutoff(($this->now)());

        for ($pass = 0; $pass < self::PASSES; $pass++) {
            if (! $this->content->erase($endedBefore, self::BATCH)) {
                return;
            }
        }
    }
}
