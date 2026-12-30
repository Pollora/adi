<?php

declare(strict_types=1);

namespace Pollora\Adi\Application;

use Closure;
use DateTimeImmutable;
use Pollora\Adi\Domain\Change\Change;
use Pollora\Adi\Domain\Change\ChangeStatus;
use Pollora\Adi\Domain\Change\RecordedChange;
use Pollora\Adi\Domain\Change\Reversal;
use Pollora\Adi\Domain\Change\Unrestored;
use Pollora\Adi\Domain\Exception\ApprovalException;
use Pollora\Adi\Domain\Exception\ChangesetException;
use Pollora\Adi\Domain\Port\ChangeReversal;
use Pollora\Adi\Domain\Port\Reviewers;
use Pollora\Adi\Domain\Port\RunJournal;
use Pollora\Adi\Domain\Port\RunStore;
use Pollora\Adi\Domain\Port\UndoableChangesets;
use Pollora\Adi\Domain\Run\Run;
use Pollora\Adi\Domain\Run\RunEvent;
use Pollora\Adi\Domain\Run\RunEventType;

/**
 * A person takes back what a run wrote, newest change first.
 *
 * Nothing is written over somebody else's work: an object is restored only when the
 * fields the run touched still hold what the run left there. Every change is looked
 * at before the first is restored, and one that moved since refuses the whole undo.
 * What cannot be put back is reported, and the rest is restored. A restore that
 * fails keeps the older changes of its object as they are.
 *
 * Undoing also discards what the run proposed and nobody applied.
 *
 * Neither the kill switch nor the removal of an agent stops an undo: that is when
 * it is needed. Give the id of the user who is asking, never one they sent.
 */
final readonly class UndoRun
{
    /** Stands for every field of an object. */
    private const string ALL = '*';

    /** @var Closure(): DateTimeImmutable */
    private Closure $now;

    /**
     * @param  (Closure(): DateTimeImmutable)|null  $now  The clock.
     */
    public function __construct(
        private RunStore $runs,
        private RunJournal $journal,
        private UndoableChangesets $changesets,
        private ChangeReversal $reversal,
        private Reviewers $reviewers,
        ?Closure $now = null,
    ) {
        $this->now = $now ?? static fn (): DateTimeImmutable => new DateTimeImmutable;
    }

    /**
     * @throws ApprovalException When this user may not.
     * @throws ChangesetException When the run is not over, is being applied or undone, or wrote nothing.
     */
    public function undo(string $runId, int $userId): Reversal
    {
        if (! $this->reviewers->isPerson($userId)) {
            throw ApprovalException::notAPerson($userId);
        }

        // Before looking the run up: who may not undo learns nothing about it.
        if (! $this->reviewers->mayApprove($userId)) {
            throw ApprovalException::notAllowed($userId);
        }

        $run = $this->runs->find($runId);

        // A run that goes on may write again while it is undone.
        if (! $run instanceof Run || ! $run->status->isFinal()) {
            throw ChangesetException::notOver($runId);
        }

        return $this->changesets->exclusively($runId, fn (): Reversal => $this->reverse($run, $userId));
    }

    private function reverse(Run $run, int $userId): Reversal
    {
        $written = array_values(array_filter(
            array_reverse($this->changesets->of($run->id)),
            static fn (RecordedChange $change): bool => ! in_array($change->status, [ChangeStatus::Pending, ChangeStatus::Discarded, ChangeStatus::Undone], true),
        ));

        if ($written === []) {
            throw ChangesetException::nothingWritten($run->id);
        }

        [$steps, $unrestored, $conflicts] = $this->plan($run, $written);

        if ($conflicts !== [] || $steps === []) {
            return new Reversal(0, $unrestored, $conflicts);
        }

        $this->journal->record(new RunEvent($run->id, RunEventType::ChangesetUndone, ($this->now)(), ['by' => $userId]));
        $this->discardProposals($run->id);
        $restored = 0;

        /** @var array<string, true> $stuck Objects a restore failed on: what came before stays too. */
        $stuck = [];

        foreach ($steps as [$change, $expected, $write]) {
            $object = $change->change?->type."\0".$change->change?->objectId;

            if (isset($stuck[$object])) {
                $unrestored[] = $this->unrestored($change, 'A later change of it could not be undone.');

                continue;
            }

            if (! $write) {
                $this->changesets->undone($change->id);

                continue;
            }

            // Read again: someone may have written while the newer changes were restored.
            if (! $this->same($this->reversal->current($run, $change, $this->fields($change)), $expected)) {
                $unrestored[] = $this->unrestored($change, 'It changed while the run was being undone.');
                $stuck[$object] = true;

                continue;
            }

            $this->changesets->undoing($change->id);

            // Left as undoing: asked again, the restore is tried again.
            if (($error = $this->reversal->restore($run, $change)) !== null) {
                $unrestored[] = $this->unrestored($change, $error);
                $stuck[$object] = true;

                continue;
            }

            $this->changesets->undone($change->id);
            $restored++;

            if (! $this->reverted($change, $this->reversal->current($run, $change, $this->fields($change)))) {
                $unrestored[] = $this->unrestored($change, 'It was written back, and does not read as before.');
                $stuck[$object] = true;
            }
        }

        return new Reversal($restored, $unrestored);
    }

    /**
     * Whether an object reads as it did before a change.
     *
     * @param  array<array-key, mixed>|null  $current
     */
    private function reverted(RecordedChange $change, ?array $current): bool
    {
        $before = $change->change?->before;

        if ($before === null) {
            return $current === null || ($current['post_status'] ?? null) === 'trash';
        }

        return $this->same($current, array_intersect_key($before, array_flip($this->fields($change))));
    }

    /**
     * What to do with each change, read without writing anything. The objects are
     * followed as the newer changes will leave them.
     *
     * @param  list<RecordedChange>  $written  Newest first.
     * @return array{list<array{RecordedChange, array<array-key, mixed>|null, bool}>, list<Unrestored>, list<Unrestored>}
     *                                                                                                                    The steps, each with the state it expects and whether it writes.
     */
    private function plan(Run $run, array $written): array
    {
        $steps = [];
        $unrestored = [];
        $conflicts = [];
        /** @var array<string, array<array-key, mixed>> $restored By object. */
        $restored = [];
        /** @var array<string, list<array-key>> $blocked By object: what stays as a newer change left it. */
        $blocked = [];

        foreach ($written as $change) {
            $what = $change->change;
            $object = $what instanceof Change && $what->objectId !== null ? $what->type."\0".$what->objectId : null;
            $why = $this->whyNot($change);

            if ($why !== null) {
                // A creation that failed and named nothing made nothing.
                if (! ($change->status === ChangeStatus::Failed && $what instanceof Change && $what->before === null && $what->objectId === null)) {
                    $unrestored[] = $this->unrestored($change, $why);
                }

                if ($object !== null) {
                    $all = $what->after === null || $change->beforeFingerprint === null;
                    $blocked[$object] = array_merge($blocked[$object] ?? [], $all ? [self::ALL] : $this->fields($change));
                }

                continue;
            }

            assert($what instanceof Change && $object !== null);
            $fields = $this->fields($change);

            if (in_array(self::ALL, $blocked[$object] ?? [], true) || array_intersect($fields, $blocked[$object] ?? []) !== []) {
                $unrestored[] = $this->unrestored($change, 'A later change of it cannot be undone.');
                $blocked[$object] = array_merge($blocked[$object], $fields);

                continue;
            }

            $current = $this->reversal->current($run, $change, $fields);

            if ($current !== null) {
                $current = array_intersect_key(array_replace($current, $restored[$object] ?? []), array_flip($fields));
            }

            if ($what->before === null) {
                // Gone or in the bin: the creation is undone already.
                if ($current === null || (($current['post_status'] ?? null) === 'trash' && ($what->after['post_status'] ?? null) !== 'trash')) {
                    $steps[] = [$change, $current, false];
                } elseif ($this->same($current, $what->after)) {
                    $steps[] = [$change, $current, true];
                } else {
                    $conflicts[] = $this->unrestored($change, 'It changed since the run.');
                }

                continue;
            }

            if ($current === null && $what->after !== null) {
                $unrestored[] = $this->unrestored($change, 'It no longer exists.');
                $blocked[$object] = [self::ALL];

                continue;
            }

            if ($this->same($current, $what->before)) {
                $steps[] = [$change, $current, false];
            } elseif ($this->same($current, $what->after) || $this->interrupted($change, $current)) {
                $steps[] = [$change, $current, true];
            } else {
                $conflicts[] = $this->unrestored($change, 'It changed since the run.');
            }

            // Also after a conflict: the older changes of the object are judged on their own.
            $restored[$object] = array_replace($restored[$object] ?? [], $what->before);
        }

        return [$steps, $unrestored, $conflicts];
    }

    private function whyNot(RecordedChange $change): ?string
    {
        $what = $change->change;

        return match (true) {
            ! $what instanceof Change => 'Its ability could not say what it changed.',
            $change->status === ChangeStatus::Applying => 'Nobody knows what it did.',
            ! $what->reversible => 'It cannot be undone.',
            // Without the earlier values, restoring would read as removing.
            $change->beforeFingerprint === null || ($what->before === null && $change->beforeFingerprint !== Change::fingerprint(null)) => 'What it held before is erased.',
            $what->objectId === null => 'What it made is not known.',
            ! $this->reversal->restorable($change) => 'Its ability can no longer put it back.',
            default => null,
        };
    }

    /**
     * A restore that was cut short leaves each field either as before or as after.
     *
     * @param  array<array-key, mixed>|null  $current
     */
    private function interrupted(RecordedChange $change, ?array $current): bool
    {
        $what = $change->change;

        if ($change->status !== ChangeStatus::Undoing || $current === null || ! $what instanceof Change) {
            return false;
        }

        foreach ($current as $field => $value) {
            $held = [$field => $value];

            if (! $this->same($held, array_intersect_key($what->before ?? [], $held)) && ! $this->same($held, array_intersect_key($what->after ?? [], $held))) {
                return false;
            }
        }

        return true;
    }

    /**
     * Proposals left by a run that is taken back are no longer to be applied.
     */
    private function discardProposals(string $runId): void
    {
        $pending = [];

        foreach ($this->changesets->of($runId) as $change) {
            if ($change->status === ChangeStatus::Pending) {
                $pending[] = $change->id;
            }
        }

        if ($pending !== []) {
            $this->changesets->discard($pending);
        }
    }

    /**
     * @return list<array-key>
     */
    private function fields(RecordedChange $change): array
    {
        return array_keys($change->change->after ?? $change->change->before ?? []);
    }

    /**
     * @param  array<array-key, mixed>|null  $one
     * @param  array<array-key, mixed>|null  $other
     */
    private function same(?array $one, ?array $other): bool
    {
        return Change::fingerprint($one) === Change::fingerprint($other);
    }

    private function unrestored(RecordedChange $change, string $why): Unrestored
    {
        return new Unrestored($change->ability, $change->change?->type, $change->change?->objectId, $why);
    }
}
