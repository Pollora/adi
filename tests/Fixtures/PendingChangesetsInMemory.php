<?php

declare(strict_types=1);

namespace Pollora\Adi\Tests\Fixtures;

use DateTimeImmutable;
use Pollora\Adi\Domain\Change\Change;
use Pollora\Adi\Domain\Change\ChangeStatus;
use Pollora\Adi\Domain\Change\RecordedChange;
use Pollora\Adi\Domain\Exception\RunStoreException;
use Pollora\Adi\Domain\Port\PendingChangesets;
use Pollora\Adi\Domain\Tool\ToolCall;

/** A store that keeps what is proposed, for tests of the gateway without a database. */
final class PendingChangesetsInMemory implements PendingChangesets
{
    /** @var list<RecordedChange> */
    public array $changes = [];

    /** @var list<int> */
    public array $discarded = [];

    /** How many proposals are taken before the next one fails. */
    public int $room = PHP_INT_MAX;

    public bool $claimable = true;

    public function begin(string $runId, ToolCall $call, int $rank, ?Change $change): int
    {
        throw RunStoreException::writeFailed('A dry run makes no change.');
    }

    public function complete(int $id, ChangeStatus $status, ?string $objectId, ?array $after): void
    {
        throw RunStoreException::writeFailed('A dry run makes no change.');
    }

    public function propose(string $runId, ToolCall $call, int $rank, Change $change): int
    {
        if (count($this->changes) >= $this->room) {
            throw RunStoreException::writeFailed('Full.');
        }

        $id = count($this->changes);
        $this->changes[] = new RecordedChange($id, $runId, $call->id, $call->position, $call->index, $rank, $call->ability, $call->arguments, $change, Change::fingerprint($change->before), ChangeStatus::Pending, new DateTimeImmutable);

        return $id;
    }

    public function discard(array $ids): void
    {
        $this->discarded = [...$this->discarded, ...$ids];
    }

    public function claim(array $ids): bool
    {
        return $this->claimable;
    }

    public function of(string $runId): array
    {
        return array_values(array_filter($this->changes, static fn (RecordedChange $change): bool => $change->runId === $runId));
    }
}
