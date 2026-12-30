<?php

declare(strict_types=1);

namespace Pollora\Adi\Tests\Fixtures;

use Closure;
use DateTimeImmutable;
use Pollora\Adi\Domain\Change\Change;
use Pollora\Adi\Domain\Change\ChangeStatus;
use Pollora\Adi\Domain\Change\RecordedChange;
use Pollora\Adi\Domain\Exception\ChangesetException;
use Pollora\Adi\Domain\Port\ChangeReversal;
use Pollora\Adi\Domain\Port\UndoableChangesets;
use Pollora\Adi\Domain\Run\Run;
use Pollora\Adi\Domain\Tool\ToolCall;

/**
 * Changesets and the objects they touch, both in memory: a site an undo can write to.
 */
final class UndoableChangesetsInMemory implements ChangeReversal, UndoableChangesets
{
    /** @var array<int, RecordedChange> */
    public array $changes = [];

    /** @var array<string, array<string, mixed>> Fields by `type#id`. */
    public array $objects = [];

    /** @var list<string> Writes of an undo, in their order. */
    public array $restores = [];

    public bool $busy = false;

    public bool $restorable = true;

    /** An object whose restores say they worked and change nothing. */
    public ?string $ignores = null;

    /** Says why a restore fails; null when it works. Called after nothing was written. */
    public ?Closure $failing = null;

    /** Run after each restore, as someone writing meanwhile. */
    public ?Closure $after = null;

    /**
     * A write as a run made it: recorded, and left on the site.
     *
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    public function wrote(string $type, ?string $id, ?array $before, ?array $after, ChangeStatus $status = ChangeStatus::Applied, bool $reversible = true): int
    {
        if ($id !== null && $status !== ChangeStatus::Pending) {
            if ($after === null) {
                unset($this->objects["{$type}#{$id}"]);
            } else {
                $this->objects["{$type}#{$id}"] = array_replace($this->objects["{$type}#{$id}"] ?? [], $after);
            }
        }

        $key = count($this->changes) + 1;
        $this->changes[$key] = new RecordedChange($key, 'run-1', "call-{$key}", $key, 0, 0, 'site/write', [], new Change($type, $id, $before, $after, $reversible), Change::fingerprint($before), $status, new DateTimeImmutable);

        return $key;
    }

    /** The record as a purge leaves it. */
    public function erase(int $id): void
    {
        $was = $this->changes[$id];
        $this->changes[$id] = $this->with($was, new Change($was->change->type, $was->change->objectId, null, null, $was->change->reversible), null, $was->status);
    }

    public function status(int $id): ChangeStatus
    {
        return $this->changes[$id]->status;
    }

    public function mark(int $id, ChangeStatus $status): void
    {
        $was = $this->changes[$id];
        $this->changes[$id] = $this->with($was, $was->change, $was->beforeFingerprint, $status);
    }

    public function restorable(RecordedChange $change): bool
    {
        return $this->restorable;
    }

    public function current(Run $run, RecordedChange $change, array $fields): ?array
    {
        $object = $this->objects["{$change->change->type}#{$change->change->objectId}"] ?? null;

        return $object === null ? null : array_intersect_key($object, array_flip($fields));
    }

    public function restore(Run $run, RecordedChange $change): ?string
    {
        $what = $change->change;
        $key = "{$what->type}#{$what->objectId}";

        if ($this->failing instanceof Closure && ($why = ($this->failing)($change)) !== null) {
            return $why;
        }

        $this->restores[] = $key;

        if ($this->ignores === $key) {
            return null;
        }

        if ($what->before !== null) {
            $this->objects[$key] = array_replace($this->objects[$key] ?? [], $what->before);
        } elseif ($what->type === 'post') {
            $this->objects[$key]['post_status'] = 'trash';
        } else {
            unset($this->objects[$key]);
        }

        ($this->after ?? static fn (): null => null)($change);

        return null;
    }

    public function exclusively(string $runId, Closure $work): mixed
    {
        return $this->busy ? throw ChangesetException::busy($runId) : $work();
    }

    public function undoing(int $id): void
    {
        $this->mark($id, ChangeStatus::Undoing);
    }

    public function undone(int $id): void
    {
        $this->mark($id, ChangeStatus::Undone);
    }

    public function of(string $runId): array
    {
        return array_values(array_filter($this->changes, static fn (RecordedChange $change): bool => $change->runId === $runId));
    }

    public function begin(string $runId, ToolCall $call, int $rank, ?Change $change): int
    {
        return $this->wrote($change->type, $change->objectId, $change->before, $change->after, ChangeStatus::Applying);
    }

    public function complete(int $id, ChangeStatus $status, ?string $objectId, ?array $after): void
    {
        $this->mark($id, $status);
    }

    public function propose(string $runId, ToolCall $call, int $rank, Change $change): int
    {
        return $this->wrote($change->type, $change->objectId, $change->before, $change->after, ChangeStatus::Pending);
    }

    public function discard(array $ids): void
    {
        foreach ($ids as $id) {
            $this->mark($id, ChangeStatus::Discarded);
        }
    }

    public function claim(array $ids): bool
    {
        return true;
    }

    private function with(RecordedChange $was, Change $change, ?string $fingerprint, ChangeStatus $status): RecordedChange
    {
        return new RecordedChange($was->id, $was->runId, $was->callId, $was->position, $was->index, $was->rank, $was->ability, $was->arguments, $change, $fingerprint, $status, $was->createdAt);
    }
}
