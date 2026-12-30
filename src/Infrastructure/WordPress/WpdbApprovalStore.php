<?php

declare(strict_types=1);

namespace Pollora\Adi\Infrastructure\WordPress;

use DateTimeImmutable;
use DateTimeZone;
use Pollora\Adi\Domain\Approval\Approval;
use Pollora\Adi\Domain\Exception\RunStoreException;
use Pollora\Adi\Domain\Port\ApprovalCounter;
use Pollora\Adi\Domain\Port\ApprovalStore;
use Pollora\Adi\Domain\Run\RunStatus;
use wpdb;

/**
 * Approval requests and decisions in the database of the site.
 */
final class WpdbApprovalStore implements ApprovalCounter, ApprovalStore
{
    /** Characters of a comment kept: under the 65535 bytes of its column, whatever they are. */
    private const int COMMENT_LENGTH = 2000;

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
    public function request(Approval $approval): void
    {
        // A place already asked about is an expected answer, not an error to print or log.
        $shown = $this->database->suppress_errors(true);

        $inserted = $this->database->insert($this->schema->approvals(), [
            'id' => $approval->id,
            'run_id' => $approval->runId,
            'message_seq' => $approval->position,
            'call_index' => $approval->index,
            'ability' => $approval->ability,
            'arguments' => Json::encode($approval->arguments),
            'fingerprint' => $approval->fingerprint,
            'requested_at' => $this->utc($approval->requestedAt),
        ]);

        $error = $this->database->last_error;
        $this->database->suppress_errors($shown);

        if ($inserted !== false) {
            return;
        }

        $held = $this->database->get_var($this->database->prepare(
            'SELECT id FROM %i WHERE run_id = %s AND message_seq = %d AND call_index = %d',
            $this->schema->approvals(),
            $approval->runId,
            $approval->position,
            $approval->index,
        ));

        if ($held === null) {
            throw RunStoreException::writeFailed($error);
        }
    }

    /**
     * {@inheritDoc}
     *
     * @throws RunStoreException
     */
    public function find(string $id): ?Approval
    {
        return $this->read((string) $this->database->prepare('SELECT * FROM %i WHERE id = %s', $this->schema->approvals(), $id))[0] ?? null;
    }

    /**
     * {@inheritDoc}
     *
     * @throws RunStoreException
     */
    public function forRun(string $runId): array
    {
        return $this->read((string) $this->database->prepare(
            'SELECT * FROM %i WHERE run_id = %s ORDER BY message_seq, call_index',
            $this->schema->approvals(),
            $runId,
        ));
    }

    /**
     * {@inheritDoc}
     *
     * @throws RunStoreException
     */
    public function decide(string $id, bool $approved, int $by, DateTimeImmutable $at, string $comment, ?int $editorialOwner, ?array $edited = null): bool
    {
        [$clean] = Json::decode(Json::encode([$comment]));

        $changed = $this->database->query((string) $this->database->prepare(
            "UPDATE %i SET approved = %d, decided_by = %d, decided_at = %s, comment = NULLIF(%s, ''), editorial_owner = NULLIF(%d, 0), edited_arguments = NULLIF(%s, '') WHERE id = %s AND approved IS NULL",
            $this->schema->approvals(),
            (int) $approved,
            $by,
            $this->utc($at),
            mb_substr((string) $clean, 0, self::COMMENT_LENGTH),
            (int) $editorialOwner,
            $edited === null ? '' : Json::encode($edited),
            $id,
        ));

        if ($changed === false) {
            throw RunStoreException::writeFailed($this->database->last_error);
        }

        return $changed === 1;
    }

    /**
     * {@inheritDoc}
     *
     * @throws RunStoreException
     */
    public function pendingCount(): int
    {
        $count = $this->database->get_var((string) $this->database->prepare(
            'SELECT COUNT(*) FROM %i a INNER JOIN %i r ON r.id = a.run_id WHERE a.approved IS NULL AND r.status = %s',
            $this->schema->approvals(),
            $this->schema->runs(),
            RunStatus::AwaitingApproval->value,
        ));

        if ($count === null || $this->database->last_error !== '') {
            throw RunStoreException::readFailed($this->database->last_error);
        }

        return (int) $count;
    }

    /**
     * {@inheritDoc}
     *
     * @throws RunStoreException
     */
    public function pending(int $limit): array
    {
        return $this->read((string) $this->database->prepare(
            'SELECT a.* FROM %i a INNER JOIN %i r ON r.id = a.run_id WHERE a.approved IS NULL AND r.status = %s ORDER BY a.requested_at, a.run_id, a.message_seq, a.call_index LIMIT %d',
            $this->schema->approvals(),
            $this->schema->runs(),
            RunStatus::AwaitingApproval->value,
            $limit,
        ));
    }

    /**
     * {@inheritDoc}
     *
     * @throws RunStoreException
     */
    public function settled(DateTimeImmutable $since, int $limit): array
    {
        $ids = $this->database->get_col($this->database->prepare(
            'SELECT r.id FROM %i r INNER JOIN %i a ON a.run_id = r.id WHERE r.status = %s AND r.changed_at <= %s'
            .' GROUP BY r.id, r.changed_at HAVING SUM(a.approved IS NULL) = 0 OR SUM(a.approved = 0) > 0 ORDER BY r.changed_at, r.id LIMIT %d',
            $this->schema->runs(),
            $this->schema->approvals(),
            RunStatus::AwaitingApproval->value,
            $this->utc($since),
            $limit,
        ));

        if ($this->database->last_error !== '') {
            throw RunStoreException::readFailed($this->database->last_error);
        }

        return array_values(array_map(strval(...), $ids));
    }

    /**
     * @return list<Approval>
     *
     * @throws RunStoreException
     */
    private function read(string $query): array
    {
        $rows = $this->database->get_results($query, ARRAY_A);

        if ($this->database->last_error !== '') {
            throw RunStoreException::readFailed($this->database->last_error);
        }

        $utc = new DateTimeZone('UTC');

        return array_values(array_map(static fn (array $row): Approval => new Approval(
            (string) $row['id'],
            (string) $row['run_id'],
            (int) $row['message_seq'],
            (int) $row['call_index'],
            (string) $row['ability'],
            Json::decode((string) $row['arguments']),
            (string) $row['fingerprint'],
            new DateTimeImmutable((string) $row['requested_at'], $utc),
            $row['approved'] === null ? null : (bool) $row['approved'],
            $row['decided_by'] === null ? null : (int) $row['decided_by'],
            $row['decided_at'] === null ? null : new DateTimeImmutable((string) $row['decided_at'], $utc),
            $row['comment'] === null ? null : (string) $row['comment'],
            $row['editorial_owner'] === null ? null : (int) $row['editorial_owner'],
            ($row['edited_arguments'] ?? null) === null ? null : Json::decode((string) $row['edited_arguments']),
        ), (array) $rows));
    }

    /**
     * A moment as stored.
     */
    private function utc(DateTimeImmutable $at): string
    {
        return $at->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
