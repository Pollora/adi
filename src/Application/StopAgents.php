<?php

declare(strict_types=1);

namespace Pollora\Adi\Application;

use Closure;
use DateTimeImmutable;
use Pollora\Adi\AgentRegistry;
use Pollora\Adi\Domain\Exception\AgentNotFoundException;
use Pollora\Adi\Domain\Port\KillSwitch;
use Pollora\Adi\Domain\Port\RunJournal;
use Pollora\Adi\Domain\Port\RunStore;
use Pollora\Adi\Domain\Run\Run;
use Pollora\Adi\Domain\Run\RunEvent;
use Pollora\Adi\Domain\Run\RunEventType;
use Pollora\Adi\Domain\Run\RunStatus;
use Throwable;

/**
 * The kill switch, for all agents or one.
 *
 * Stopping refuses new runs and cancels the ones that wait, for a worker or for an
 * approval. A running run stops before its next model call or tool call: what is
 * already on its way is not interrupted.
 */
final readonly class StopAgents
{
    /** Waiting runs read at a time. */
    private const int BATCH = 100;

    private const string REASON = 'Stopped by the kill switch.';

    /** @var Closure(): DateTimeImmutable */
    private Closure $now;

    /**
     * @param  (Closure(): DateTimeImmutable)|null  $now  The clock.
     */
    public function __construct(
        private AgentRegistry $agents,
        private RunStore $runs,
        private RunJournal $journal,
        private KillSwitch $killSwitch,
        ?Closure $now = null,
    ) {
        $this->now = $now ?? static fn (): DateTimeImmutable => new DateTimeImmutable;
    }

    /**
     * @param  string|null  $agentId  The agent to stop, or null for all of them.
     * @return int Waiting runs cancelled.
     *
     * @throws AgentNotFoundException So that a mistyped id is not taken for a stopped agent.
     * @throws Throwable The first error met while cancelling; the switch is on by then.
     */
    public function stop(?string $agentId = null): int
    {
        if ($agentId !== null) {
            $this->agents->get($agentId);
        }

        // First the switch: a run queued from here on is refused or cancels itself.
        $this->killSwitch->stop($agentId);

        $cancelled = 0;
        $failure = null;

        do {
            $passed = 0;

            foreach ($this->runs->waiting($agentId, self::BATCH) as $id) {
                try {
                    $passed += $this->cancel($id) ? 1 : 0;
                } catch (Throwable $error) {
                    $failure ??= $error;
                }
            }

            $cancelled += $passed;
        } while ($passed > 0);

        if ($failure instanceof Throwable) {
            throw $failure;
        }

        return $cancelled;
    }

    /**
     * Let agents work again. Runs already cancelled stay cancelled.
     *
     * @param  string|null  $agentId  The agent stopped by name, or null for the stop of all of them.
     */
    public function resume(?string $agentId = null): void
    {
        $this->killSwitch->resume($agentId);
    }

    private function cancel(string $runId): bool
    {
        $run = $this->runs->find($runId);

        if (! $run instanceof Run || ! in_array($run->status, [RunStatus::Queued, RunStatus::AwaitingApproval], true)) {
            return false;
        }

        $cancelled = $this->runs->update($run->become(RunStatus::Cancelled, ($this->now)(), self::REASON));

        if (! $cancelled instanceof Run) {
            return false;
        }

        $this->journal->record(new RunEvent($runId, RunEventType::StatusChanged, ($this->now)(), ['status' => RunStatus::Cancelled->value, 'reason' => self::REASON]));

        return true;
    }
}
