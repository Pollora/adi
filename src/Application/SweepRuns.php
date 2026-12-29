<?php

declare(strict_types=1);

namespace Pollora\Adi\Application;

use Closure;
use DateTimeImmutable;
use Pollora\Adi\AgentRegistry;
use Pollora\Adi\Domain\Agent\RunLimits;
use Pollora\Adi\Domain\Port\Dispatcher;
use Pollora\Adi\Domain\Port\RunJournal;
use Pollora\Adi\Domain\Port\RunStore;
use Pollora\Adi\Domain\Run\Run;
use Pollora\Adi\Domain\Run\RunEvent;
use Pollora\Adi\Domain\Run\RunEventType;
use Pollora\Adi\Domain\Run\RunStatus;
use Throwable;

/**
 * Picks up what a lost or killed process left behind.
 *
 * A run still queued is sent again: taking it is atomic, so sending it twice is
 * harmless. A run running for longer than it may is failed, never started
 * again: what it had already written to the site may not be written twice.
 * A run waiting for a person is left alone; one whose decision was not acted on,
 * because a process died or its agent was full, is settled again.
 */
final readonly class SweepRuns
{
    /** Seconds a queued run waits before it is sent again, and a running one is allowed past its limit. */
    private const int GRACE = 300;

    /** Runs of each status looked at in one sweep. */
    private const int BATCH = 100;

    /** @var Closure(): DateTimeImmutable */
    private Closure $now;

    /**
     * @param  (Closure(): DateTimeImmutable)|null  $now  The clock.
     */
    public function __construct(
        private AgentRegistry $agents,
        private RunStore $runs,
        private RunJournal $journal,
        private Dispatcher $dispatcher,
        private SettleRun $settlement,
        ?Closure $now = null,
    ) {
        $this->now = $now ?? static fn (): DateTimeImmutable => new DateTimeImmutable;
    }

    /**
     * One pass over the runs left behind.
     *
     * @throws Throwable The first error met, once every other run has been seen to.
     */
    public function sweep(): void
    {
        $since = ($this->now)()->modify('-'.self::GRACE.' seconds');
        $first = null;

        foreach ([RunStatus::Queued, RunStatus::Running] as $status) {
            foreach ($this->runs->idle($status, $since, self::BATCH) as $id) {
                try {
                    $run = $this->runs->find($id);

                    match ($run?->status) {
                        RunStatus::Queued => $this->resend($run),
                        RunStatus::Running => $this->abandon($run),
                        default => null,
                    };
                } catch (Throwable $error) {
                    $first ??= $error;
                }
            }
        }

        foreach ($this->settlement->left($since, self::BATCH) as $id) {
            try {
                $this->settlement->settle($id);
            } catch (Throwable $error) {
                $first ??= $error;
            }
        }

        if ($first instanceof Throwable) {
            throw $first;
        }
    }

    /**
     * Send a queued run again, once it is written that it was.
     *
     * A run refused because its agent is full stays queued: left as old as it was, it
     * would be picked first by every sweep and hide the runs behind a full batch. It is
     * written before it is sent, so that the worker reads the version it will change.
     *
     * @throws Throwable
     */
    private function resend(Run $run): void
    {
        if ($this->runs->update($run->resent(($this->now)())) instanceof Run) {
            $this->dispatcher->dispatch($run->id);
        }
    }

    /**
     * Fail a run that has been silent longer than it may last.
     */
    private function abandon(Run $run): void
    {
        $limits = $this->limits($run->agentId);
        $now = ($this->now)();

        if ($run->changedAt > $now->modify('-'.($limits->maxSeconds + self::GRACE).' seconds')) {
            return;
        }

        $reason = 'The process running it stopped before the run ended.';
        $unknown = $this->unfinished($run->id);

        if ($unknown !== []) {
            $reason .= sprintf(' Check on the site what this did, its outcome is unknown: %s.', implode(', ', $unknown));
        }

        // Refused when the worker wrote in the meantime: it is alive.
        if ($this->runs->update($run->become(RunStatus::Failed, $now, $reason)) instanceof Run) {
            $this->journal->record(new RunEvent($run->id, RunEventType::StatusChanged, $now, ['status' => RunStatus::Failed->value, 'reason' => $reason]));
        }
    }

    /**
     * The limits of an agent. One removed since, or whose definition no longer
     * builds, still has its runs closed, on the default limits.
     */
    private function limits(string $agentId): RunLimits
    {
        try {
            return $this->agents->get($agentId)->policy->limits;
        } catch (Throwable) {
            return new RunLimits;
        }
    }

    /**
     * The abilities that were started and never reported back.
     *
     * @return list<string>
     */
    private function unfinished(string $runId): array
    {
        $started = [];

        foreach ($this->journal->of($runId) as $event) {
            if ($event->type !== RunEventType::ToolStarted && $event->type !== RunEventType::ToolCalled) {
                continue;
            }

            $place = json_encode([$event->details['position'] ?? null, $event->details['index'] ?? null], JSON_THROW_ON_ERROR);

            if ($event->type === RunEventType::ToolStarted) {
                $started[$place] = (string) ($event->details['ability'] ?? '');
            } else {
                unset($started[$place]);
            }
        }

        return array_values(array_unique($started));
    }
}
