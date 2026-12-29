<?php

declare(strict_types=1);

namespace Pollora\Adi\Application;

use Closure;
use DateTimeImmutable;
use Pollora\Adi\Domain\Port\ChangeContent;
use Pollora\Adi\Domain\Port\PendingContent;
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

        $this->inPasses(fn (): bool => $this->content->erase($endedBefore, self::BATCH));

        if ($this->content instanceof ChangeContent) {
            $changedBefore = $this->retention->changesetCutoff(($this->now)());
            $this->inPasses(fn (): bool => $this->content->eraseChanges($changedBefore, self::BATCH));
        }

        if ($this->content instanceof PendingContent) {
            $proposedBefore = $this->retention->pendingCutoff(($this->now)());
            $this->inPasses(fn (): bool => $this->content->discardPending($proposedBefore, self::BATCH));
        }
    }

    /**
     * @param  Closure(): bool  $erase  Says whether some may be left.
     */
    private function inPasses(Closure $erase): void
    {
        for ($pass = 0; $pass < self::PASSES; $pass++) {
            if (! $erase()) {
                return;
            }
        }
    }
}
