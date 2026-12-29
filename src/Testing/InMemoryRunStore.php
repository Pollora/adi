<?php

declare(strict_types=1);

namespace Pollora\Adi\Testing;

use DateTimeImmutable;
use Pollora\Adi\Domain\Port\RunStore;
use Pollora\Adi\Domain\Run\Run;
use Pollora\Adi\Domain\Run\RunStatus;

/**
 * Runs kept for the length of a test.
 */
final class InMemoryRunStore implements RunStore
{
    /** @var array<string, Run> */
    private array $runs = [];

    public function add(Run $run): bool
    {
        foreach ($this->runs as $stored) {
            if ($stored->key->equals($run->key)) {
                return false;
            }
        }

        $this->runs[$run->id] = $run;

        return true;
    }

    public function find(string $id): ?Run
    {
        return $this->runs[$id] ?? null;
    }

    public function update(Run $run): ?Run
    {
        if (($this->runs[$run->id] ?? null)?->revision !== $run->revision) {
            return null;
        }

        return $this->runs[$run->id] = $run->atRevision($run->revision + 1);
    }

    public function take(Run $running, int $limit): ?Run
    {
        $busy = array_filter($this->runs, static fn (Run $run): bool => $run->agentId === $running->agentId && $run->status === RunStatus::Running);

        return count($busy) >= $limit ? null : $this->update($running);
    }

    public function waiting(?string $agentId, int $limit): array
    {
        $waiting = array_filter($this->runs, static fn (Run $run): bool => in_array($run->status, [RunStatus::Queued, RunStatus::AwaitingApproval], true)
            && ($agentId === null || $run->agentId === $agentId));

        return array_slice(array_keys($waiting), 0, $limit);
    }

    public function idle(RunStatus $status, DateTimeImmutable $since, int $limit): array
    {
        $idle = array_filter($this->runs, static fn (Run $run): bool => $run->status === $status && $run->changedAt <= $since);
        uasort($idle, static fn (Run $one, Run $other): int => $one->changedAt <=> $other->changedAt);

        return array_slice(array_keys($idle), 0, $limit);
    }
}
