<?php

declare(strict_types=1);

namespace Pollora\Adi\Tests\Fixtures;

use Pollora\Adi\Domain\Change\Change;
use Pollora\Adi\Domain\Change\ChangeStatus;
use Pollora\Adi\Domain\Port\ChangesetStore;
use Pollora\Adi\Domain\Tool\ToolCall;

/** A store that only counts, for tests of the gateway without a database. */
final class ChangesetsInMemory implements ChangesetStore
{
    /** @var list<ChangeStatus> */
    public array $statuses = [];

    public function begin(string $runId, ToolCall $call, int $rank, ?Change $change): int
    {
        $this->statuses[] = ChangeStatus::Applying;

        return count($this->statuses) - 1;
    }

    public function complete(int $id, ChangeStatus $status, ?string $objectId, ?array $after): void
    {
        array_splice($this->statuses, $id, 1, [$status]);
    }

    public function of(string $runId): array
    {
        return [];
    }
}
