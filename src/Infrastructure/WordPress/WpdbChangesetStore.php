<?php

declare(strict_types=1);

namespace Pollora\Adi\Infrastructure\WordPress;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Pollora\Adi\Domain\Change\Change;
use Pollora\Adi\Domain\Change\ChangeStatus;
use Pollora\Adi\Domain\Change\RecordedChange;
use Pollora\Adi\Domain\Exception\ChangesetException;
use Pollora\Adi\Domain\Exception\RunStoreException;
use Pollora\Adi\Domain\Port\UndoableChangesets;
use Pollora\Adi\Domain\Tool\ToolCall;
use wpdb;

/**
 * Changesets in the database of the site. RunSchema creates their table.
 */
final class WpdbChangesetStore implements UndoableChangesets
{
    /** Seconds to wait for another process to be done with a run. */
    private const int LOCK_WAIT = 5;

    private readonly RunSchema $schema;

    /**
     * @param  wpdb  $database  The database of the site.
     */
    public function __construct(private readonly wpdb $database)
    {
        $this->schema = new RunSchema($database);
    }

    /**
     * {@inheritDoc}
     */
    public function begin(string $runId, ToolCall $call, int $rank, ?Change $change): int
    {
        return $this->add($runId, $call, $rank, $change, ChangeStatus::Applying);
    }

    /**
     * {@inheritDoc}
     */
    public function propose(string $runId, ToolCall $call, int $rank, Change $change): int
    {
        return $this->add($runId, $call, $rank, $change, ChangeStatus::Pending);
    }

    /**
     * {@inheritDoc}
     */
    public function discard(array $ids): void
    {
        $this->setAside($ids, ChangeStatus::Pending);
    }

    /**
     * {@inheritDoc}
     */
    public function complete(int $id, ChangeStatus $status, ?string $objectId, ?array $after): void
    {
        $row = [
            'status' => $status->value,
            'object_id' => $objectId,
            'after_state' => Json::encode(['state' => $after]),
            // A purge may have erased it while it was made: what is written here is erased by the next one.
            'redacted' => 0,
        ];
        $updated = $this->database->update($this->schema->changesets(), $row, ['id' => $id], $this->formats($row), ['%d']);

        if ($updated === false) {
            throw RunStoreException::writeFailed($this->database->last_error);
        }
    }

    /**
     * {@inheritDoc}
     *
     * @throws RunStoreException
     */
    public function of(string $runId): array
    {
        $rows = $this->database->get_results((string) $this->database->prepare('SELECT * FROM %i WHERE run_id = %s ORDER BY id', $this->schema->changesets(), $runId), ARRAY_A);

        if ($this->database->last_error !== '') {
            throw RunStoreException::readFailed($this->database->last_error);
        }

        return array_values(array_map($this->read(...), (array) $rows));
    }

    /**
     * {@inheritDoc}
     *
     * One statement: of two processes, the database lets one take them.
     */
    public function claim(array $ids): bool
    {
        $claimed = $this->database->query((string) $this->database->prepare(
            'UPDATE %i SET status = %s WHERE status = %s AND id IN ('.implode(', ', array_fill(0, count($ids), '%d')).')',
            $this->schema->changesets(),
            ChangeStatus::Applying->value,
            ChangeStatus::Pending->value,
            ...$ids,
        ));

        if ($claimed === false) {
            throw RunStoreException::writeFailed($this->database->last_error);
        }

        if ($claimed === count($ids)) {
            return true;
        }

        // Some were discarded meanwhile, and another process would have taken all or none: those
        // taken here are never made.
        if ($claimed > 0) {
            $this->setAside($ids, ChangeStatus::Applying);
        }

        return false;
    }

    /**
     * {@inheritDoc}
     */
    public function exclusively(string $runId, Closure $work): mixed
    {
        // Names are shared by the whole database server, so the table is part of it.
        $lock = 'adi_'.md5($this->schema->changesets().'|'.$runId);

        if ((int) $this->database->get_var($this->database->prepare('SELECT GET_LOCK(%s, %d)', $lock, self::LOCK_WAIT)) !== 1) {
            throw ChangesetException::busy($runId);
        }

        try {
            return $work();
        } finally {
            $this->database->get_var($this->database->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
    }

    /**
     * {@inheritDoc}
     */
    public function undoing(int $id): void
    {
        $this->mark($id, ChangeStatus::Undoing);
    }

    /**
     * {@inheritDoc}
     */
    public function undone(int $id): void
    {
        $this->mark($id, ChangeStatus::Undone);
    }

    private function mark(int $id, ChangeStatus $status): void
    {
        if ($this->database->update($this->schema->changesets(), ['status' => $status->value], ['id' => $id], ['%s'], ['%d']) === false) {
            throw RunStoreException::writeFailed($this->database->last_error);
        }
    }

    /**
     * Discard those of these changes that are in a status, content included.
     *
     * @param  list<int>  $ids
     *
     * @throws RunStoreException
     */
    private function setAside(array $ids, ChangeStatus $from): void
    {
        foreach ($ids as $id) {
            $updated = $this->database->query((string) $this->database->prepare(
                "UPDATE %i SET status = %s, arguments = '[]', before_state = '[]', after_state = '[]', before_fingerprint = NULL, redacted = 1 WHERE id = %d AND status = %s",
                $this->schema->changesets(),
                ChangeStatus::Discarded->value,
                $id,
                $from->value,
            ));

            if ($updated === false) {
                throw RunStoreException::writeFailed($this->database->last_error);
            }
        }
    }

    private function add(string $runId, ToolCall $call, int $rank, ?Change $change, ChangeStatus $status): int
    {
        $row = [
            'run_id' => $runId,
            'call_id' => substr($call->id, 0, 191),
            'message_seq' => $call->position,
            'call_index' => $call->index,
            'change_rank' => $rank,
            'ability' => $call->ability,
            'arguments' => Json::encode($call->arguments),
            'object_type' => $change->type ?? '',
            'object_id' => $change?->objectId,
            'before_state' => Json::encode(['state' => $change?->before]),
            'after_state' => Json::encode(['state' => $change?->after]),
            'before_fingerprint' => $change instanceof Change ? Change::fingerprint($change->before) : null,
            'reversible' => (int) ($change->reversible ?? false),
            'status' => $status->value,
            'created_at' => (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s'),
        ];
        $inserted = $this->database->insert($this->schema->changesets(), $row, $this->formats($row));

        if ($inserted === false) {
            throw RunStoreException::writeFailed($this->database->last_error);
        }

        return (int) $this->database->insert_id;
    }

    /**
     * Left to itself, wpdb casts by column name, and takes any `object_id` for the
     * number core keeps under that name.
     *
     * @param  array<string, int|string|null>  $row
     * @return list<string>
     */
    private function formats(array $row): array
    {
        return array_values(array_map(static fn (int|string|null $value): string => is_int($value) ? '%d' : '%s', $row));
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function read(array $row): RecordedChange
    {
        /** @var array<array-key, mixed> $arguments */
        $arguments = Json::decode((string) $row['arguments']);
        /** @var array{state?: array<array-key, mixed>|null} $before */
        $before = Json::decode((string) $row['before_state']);
        /** @var array{state?: array<array-key, mixed>|null} $after */
        $after = Json::decode((string) $row['after_state']);

        return new RecordedChange(
            (int) $row['id'],
            (string) $row['run_id'],
            (string) $row['call_id'],
            $row['message_seq'] === null ? null : (int) $row['message_seq'],
            $row['call_index'] === null ? null : (int) $row['call_index'],
            (int) $row['change_rank'],
            (string) $row['ability'],
            $arguments,
            (string) $row['object_type'] === '' ? null : new Change(
                (string) $row['object_type'],
                $row['object_id'] === null ? null : (string) $row['object_id'],
                $before['state'] ?? null,
                $after['state'] ?? null,
                (bool) $row['reversible'],
            ),
            $row['before_fingerprint'] === null ? null : (string) $row['before_fingerprint'],
            ChangeStatus::from((string) $row['status']),
            new DateTimeImmutable((string) $row['created_at'], new DateTimeZone('UTC')),
        );
    }
}
