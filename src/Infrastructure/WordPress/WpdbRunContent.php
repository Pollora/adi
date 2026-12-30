<?php

declare(strict_types=1);

namespace Pollora\Adi\Infrastructure\WordPress;

use DateTimeImmutable;
use DateTimeZone;
use Pollora\Adi\Domain\Change\ChangeStatus;
use Pollora\Adi\Domain\Exception\RunStoreException;
use Pollora\Adi\Domain\Port\ChangeContent;
use Pollora\Adi\Domain\Port\PendingContent;
use Pollora\Adi\Domain\Port\RunContent;
use Pollora\Adi\Domain\Run\RunEvent;
use Pollora\Adi\Domain\Run\RunEventType;
use Pollora\Adi\Domain\Run\RunStatus;
use wpdb;

/**
 * Erases the content of ended runs from the tables of the site.
 *
 * Each table is marked on its own, so that what a worker wrote late, after its
 * run was cancelled, is found by a later purge.
 */
final class WpdbRunContent implements ChangeContent, PendingContent, RunContent
{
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
     *
     * @throws RunStoreException
     */
    public function erase(DateTimeImmutable $endedBefore, int $limit): bool
    {
        $before = $endedBefore->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');

        // Every kind is seen to, whatever the others still hold.
        $erased = [
            $this->eraseRuns($before, $limit),
            $this->eraseMessages($before, $limit),
            $this->eraseEvents($before, $limit),
            $this->eraseApprovals($before, $limit),
        ];

        return max($erased) >= $limit;
    }

    /**
     * {@inheritDoc}
     *
     * @throws RunStoreException
     */
    public function eraseChanges(DateTimeImmutable $endedBefore, int $limit): bool
    {
        $before = $endedBefore->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $ids = $this->ids((string) $this->database->prepare(
            'SELECT c.id FROM %i c INNER JOIN %i r ON r.id = c.run_id WHERE c.redacted = 0 AND c.status <> %s AND r.status IN (%s, %s, %s, %s, %s) AND r.changed_at <= %s LIMIT %d',
            $this->schema->changesets(),
            $this->schema->runs(),
            ...[ChangeStatus::Pending->value, ...$this->ended(), $before, $limit],
        ));

        foreach ($ids as $id) {
            $this->write((string) $this->database->prepare("UPDATE %i SET arguments = '[]', before_state = '[]', after_state = '[]', before_fingerprint = NULL, redacted = 1 WHERE id = %d", $this->schema->changesets(), (int) $id));
        }

        return count($ids) >= $limit;
    }

    /**
     * {@inheritDoc}
     *
     * Status and content go in one statement: a change left pending without its arguments
     * could one day run an ability on its defaults.
     *
     * @throws RunStoreException
     */
    public function discardPending(DateTimeImmutable $proposedBefore, int $limit): bool
    {
        $discarded = $this->write((string) $this->database->prepare(
            "UPDATE %i SET status = %s, arguments = '[]', before_state = '[]', after_state = '[]', before_fingerprint = NULL, redacted = 1 WHERE status = %s AND created_at <= %s ORDER BY id LIMIT %d",
            $this->schema->changesets(),
            ChangeStatus::Discarded->value,
            ChangeStatus::Pending->value,
            $proposedBefore->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
            $limit,
        ));

        return $discarded >= $limit;
    }

    private function eraseRuns(string $before, int $limit): int
    {
        return $this->write((string) $this->database->prepare(
            "UPDATE %i SET inputs = '[]', reason = NULL, purged = 1 WHERE purged = 0 AND status IN (%s, %s, %s, %s, %s) AND changed_at <= %s ORDER BY changed_at LIMIT %d",
            $this->schema->runs(),
            ...[...$this->ended(), $before, $limit],
        ));
    }

    private function eraseMessages(string $before, int $limit): int
    {
        $runs = $this->ids((string) $this->database->prepare(
            'SELECT DISTINCT m.run_id FROM %i m INNER JOIN %i r ON r.id = m.run_id WHERE r.status IN (%s, %s, %s, %s, %s) AND r.changed_at <= %s LIMIT %d',
            $this->schema->messages(),
            $this->schema->runs(),
            ...[...$this->ended(), $before, $limit],
        ));

        foreach ($runs as $run) {
            $this->write((string) $this->database->prepare('DELETE FROM %i WHERE run_id = %s', $this->schema->messages(), $run));
        }

        return count($runs);
    }

    private function eraseEvents(string $before, int $limit): int
    {
        $rows = $this->database->get_results((string) $this->database->prepare(
            'SELECT e.id, e.run_id, e.type, e.details FROM %i e INNER JOIN %i r ON r.id = e.run_id WHERE e.redacted = 0 AND r.status IN (%s, %s, %s, %s, %s) AND r.changed_at <= %s LIMIT %d',
            $this->schema->events(),
            $this->schema->runs(),
            ...[...$this->ended(), $before, $limit],
        ), ARRAY_A);
        $this->checkRead();

        foreach ((array) $rows as $row) {
            $this->write((string) $this->database->prepare(
                'UPDATE %i SET details = %s, redacted = 1 WHERE id = %d',
                $this->schema->events(),
                Json::encode($this->metadata((string) $row['run_id'], (string) $row['type'], (string) $row['details'])),
                (int) $row['id'],
            ));
        }

        return count((array) $rows);
    }

    /**
     * @return array<string, mixed>
     */
    private function metadata(string $runId, string $type, string $details): array
    {
        $type = RunEventType::tryFrom($type);

        try {
            /** @var array<string, mixed> $decoded */
            $decoded = Json::decode($details);
        } catch (RunStoreException) {
            // Unreadable: nothing of it is kept, rather than stopping every purge on it.
            return [];
        }

        return $type === null ? [] : (new RunEvent($runId, $type, new DateTimeImmutable, $decoded))->withoutContent()->details;
    }

    private function eraseApprovals(string $before, int $limit): int
    {
        $ids = $this->ids((string) $this->database->prepare(
            'SELECT a.id FROM %i a INNER JOIN %i r ON r.id = a.run_id WHERE a.redacted = 0 AND r.status IN (%s, %s, %s, %s, %s) AND r.changed_at <= %s LIMIT %d',
            $this->schema->approvals(),
            $this->schema->runs(),
            ...[...$this->ended(), $before, $limit],
        ));

        foreach ($ids as $id) {
            $this->write((string) $this->database->prepare("UPDATE %i SET arguments = '[]', edited_arguments = NULL, comment = NULL, redacted = 1 WHERE id = %s", $this->schema->approvals(), $id));
        }

        return count($ids);
    }

    /**
     * The statuses nothing follows.
     *
     * @return list<string>
     */
    private function ended(): array
    {
        return array_values(array_map(
            static fn (RunStatus $status): string => $status->value,
            array_filter(RunStatus::cases(), static fn (RunStatus $status): bool => $status->isFinal()),
        ));
    }

    /**
     * @return list<string>
     *
     * @throws RunStoreException
     */
    private function ids(string $query): array
    {
        $ids = $this->database->get_col($query);
        $this->checkRead();

        return array_values(array_map(strval(...), $ids));
    }

    /**
     * @throws RunStoreException
     */
    private function checkRead(): void
    {
        if ($this->database->last_error !== '') {
            throw RunStoreException::readFailed($this->database->last_error);
        }
    }

    /**
     * @return int Rows changed.
     *
     * @throws RunStoreException
     */
    private function write(string $query): int
    {
        $changed = $this->database->query($query);

        if ($changed === false) {
            throw RunStoreException::writeFailed($this->database->last_error);
        }

        return (int) $changed;
    }
}
