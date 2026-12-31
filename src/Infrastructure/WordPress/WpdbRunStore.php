<?php

declare(strict_types=1);

namespace Pollora\Adi\Infrastructure\WordPress;

use DateTimeImmutable;
use DateTimeZone;
use Pollora\Adi\Domain\Agent\Trigger;
use Pollora\Adi\Domain\Agent\TriggerType;
use Pollora\Adi\Domain\Change\ChangeStatus;
use Pollora\Adi\Domain\Exception\RunStoreException;
use Pollora\Adi\Domain\Money;
use Pollora\Adi\Domain\Port\RunReader;
use Pollora\Adi\Domain\Port\RunSearch;
use Pollora\Adi\Domain\Port\RunStore;
use Pollora\Adi\Domain\Run\IdempotencyKey;
use Pollora\Adi\Domain\Run\Run;
use Pollora\Adi\Domain\Run\RunFilter;
use Pollora\Adi\Domain\Run\RunStatus;
use wpdb;

/**
 * Runs in the database of the site.
 *
 * The database decides between two processes: the idempotency key is unique,
 * and a run is only changed by a writer who read its latest version.
 */
final class WpdbRunStore implements RunReader, RunSearch, RunStore
{
    /** Characters of a reason kept: under the 65535 bytes of its column, whatever they are. */
    private const int REASON_LENGTH = 2000;

    /** Seconds to wait for the lock of an agent: taking a run is a count and a write. */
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
     *
     * @throws RunStoreException
     */
    public function add(Run $run): bool
    {
        // A duplicate is an expected answer, not an error to print or log.
        $shown = $this->database->suppress_errors(true);

        // insert() keeps a null apart from user 0, whose rights would bound the run.
        $inserted = $this->database->insert($this->schema->runs(), [
            'id' => $run->id,
            'agent_id' => $run->agentId,
            'trigger_type' => $run->trigger->type->value,
            'trigger_name' => $run->trigger->name,
            'idempotency_key' => $run->key->value,
            'inputs' => Json::encode($run->inputs),
            'initiated_by' => $run->initiatedBy,
            'status' => $run->status->value,
            'cost' => $run->cost->micros,
            'steps' => $run->steps,
            'queued_at' => $this->utc($run->queuedAt),
            'changed_at' => $this->utc($run->changedAt),
            'reason' => $run->reason === null ? null : $this->text($run->reason),
            'dry_run' => (int) $run->dryRun,
            'delegated' => (int) $run->delegated,
        ]);

        $error = $this->database->last_error;
        $this->database->suppress_errors($shown);

        if ($inserted !== false) {
            return true;
        }

        // The insert failed: a duplicate only if the key is really held.
        $holder = $this->database->get_var($this->database->prepare(
            'SELECT id FROM %i WHERE idempotency_key = %s',
            $this->schema->runs(),
            $run->key->value,
        ));

        if ($holder !== null) {
            return false;
        }

        throw RunStoreException::writeFailed($error);
    }

    /**
     * {@inheritDoc}
     *
     * @throws RunStoreException
     */
    public function find(string $id): ?Run
    {
        $row = $this->database->get_row($this->database->prepare('SELECT * FROM %i WHERE id = %s', $this->schema->runs(), $id), ARRAY_A);

        if ($this->database->last_error !== '') {
            throw RunStoreException::readFailed($this->database->last_error);
        }

        return is_array($row) ? $this->run($row) : null;
    }

    /**
     * {@inheritDoc}
     *
     * @throws RunStoreException
     */
    public function page(?string $agentId, ?RunStatus $status, int $limit, int $offset): array
    {
        return $this->matching(new RunFilter($agentId, $status), $limit, $offset);
    }

    /**
     * {@inheritDoc}
     *
     * @throws RunStoreException
     */
    public function count(?string $agentId, ?RunStatus $status): int
    {
        return $this->total(new RunFilter($agentId, $status));
    }

    /**
     * {@inheritDoc}
     *
     * @throws RunStoreException
     */
    public function matching(RunFilter $filter, int $limit, int $offset): array
    {
        [$where, $values] = $this->filter($filter);
        $rows = $this->database->get_results((string) $this->database->prepare(
            'SELECT * FROM %i'.$where.' ORDER BY queued_at DESC, id DESC LIMIT %d OFFSET %d',
            $this->schema->runs(),
            ...[...$values, $limit, $offset],
        ), ARRAY_A);

        if ($this->database->last_error !== '') {
            throw RunStoreException::readFailed($this->database->last_error);
        }

        return array_values(array_map($this->run(...), (array) $rows));
    }

    /**
     * {@inheritDoc}
     *
     * @throws RunStoreException
     */
    public function total(RunFilter $filter): int
    {
        [$where, $values] = $this->filter($filter);
        $count = $this->database->get_var((string) $this->database->prepare('SELECT COUNT(*) FROM %i'.$where, $this->schema->runs(), ...$values));

        if ($this->database->last_error !== '') {
            throw RunStoreException::readFailed($this->database->last_error);
        }

        return (int) $count;
    }

    /**
     * {@inheritDoc}
     *
     * @throws RunStoreException
     */
    public function update(Run $run): ?Run
    {
        $changed = $this->database->query((string) $this->database->prepare(
            "UPDATE %i SET status = %s, cost = %d, steps = %d, changed_at = %s, reason = NULLIF(%s, ''), revision = revision + 1 WHERE id = %s AND revision = %d",
            $this->schema->runs(),
            $run->status->value,
            $run->cost->micros,
            $run->steps,
            $this->utc($run->changedAt),
            $this->text((string) $run->reason),
            $run->id,
            $run->revision,
        ));

        if ($changed === false) {
            throw RunStoreException::writeFailed($this->database->last_error);
        }

        return $changed === 1 ? $run->atRevision($run->revision + 1) : null;
    }

    /**
     * {@inheritDoc}
     *
     * The count and the write sit under one lock per agent: the database says who is
     * in, as it does for the idempotency key. A lock that cannot be had leaves the run
     * queued.
     *
     * @throws RunStoreException
     */
    public function take(Run $running, int $limit): ?Run
    {
        // Names are shared by the whole database server, so the table is part of it.
        $lock = 'adi_'.md5($this->schema->runs().'|'.$running->agentId);

        if ((int) $this->database->get_var($this->database->prepare('SELECT GET_LOCK(%s, %d)', $lock, self::LOCK_WAIT)) !== 1) {
            return null;
        }

        try {
            $busy = $this->database->get_var($this->database->prepare(
                'SELECT COUNT(*) FROM %i WHERE agent_id = %s AND status = %s',
                $this->schema->runs(),
                $running->agentId,
                RunStatus::Running->value,
            ));

            if ($this->database->last_error !== '') {
                throw RunStoreException::readFailed($this->database->last_error);
            }

            return (int) $busy >= $limit ? null : $this->update($running);
        } finally {
            $this->database->get_var($this->database->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
    }

    /**
     * {@inheritDoc}
     *
     * @throws RunStoreException
     */
    public function waiting(?string $agentId, int $limit): array
    {
        $ids = $this->database->get_col($this->database->prepare(
            "SELECT id FROM %i WHERE status IN (%s, %s) AND (%s = '' OR agent_id = %s) ORDER BY changed_at, id LIMIT %d",
            $this->schema->runs(),
            RunStatus::Queued->value,
            RunStatus::AwaitingApproval->value,
            (string) $agentId,
            (string) $agentId,
            $limit,
        ));

        if ($this->database->last_error !== '') {
            throw RunStoreException::readFailed($this->database->last_error);
        }

        return array_values(array_map(strval(...), $ids));
    }

    /**
     * {@inheritDoc}
     *
     * @throws RunStoreException
     */
    public function idle(RunStatus $status, DateTimeImmutable $since, int $limit): array
    {
        $ids = $this->database->get_col($this->database->prepare(
            'SELECT id FROM %i WHERE status = %s AND changed_at <= %s ORDER BY changed_at, id LIMIT %d',
            $this->schema->runs(),
            $status->value,
            $this->utc($since),
            $limit,
        ));

        if ($this->database->last_error !== '') {
            throw RunStoreException::readFailed($this->database->last_error);
        }

        return array_values(array_map(strval(...), $ids));
    }

    /**
     * @return array{literal-string, list<string>} The clause, made of fixed words, and what fills it.
     */
    private function filter(RunFilter $filter): array
    {
        $clauses = [];
        $values = [];

        if ($filter->agentId !== null) {
            $clauses[] = 'agent_id = %s';
            $values[] = $filter->agentId;
        }

        if ($filter->status instanceof RunStatus) {
            $clauses[] = 'status = %s';
            $values[] = $filter->status->value;
        }

        if ($filter->from instanceof DateTimeImmutable) {
            $clauses[] = 'queued_at >= %s';
            $values[] = $this->utc($filter->from);
        }

        if ($filter->to instanceof DateTimeImmutable) {
            $clauses[] = 'queued_at <= %s';
            $values[] = $this->utc($filter->to);
        }

        if ($filter->objectType !== null) {
            $object = $filter->objectId === null ? '' : ' AND object_id = %s';
            $clauses[] = 'id IN (SELECT run_id FROM %i WHERE object_type = %s'.$object.')';
            array_push($values, $this->schema->changesets(), $filter->objectType, ...($filter->objectId === null ? [] : [$filter->objectId]));
        }

        if ($filter->awaitingApply) {
            $clauses[] = 'status = %s AND id IN (SELECT run_id FROM %i WHERE status = %s)';
            array_push($values, RunStatus::Completed->value, $this->schema->changesets(), ChangeStatus::Pending->value);
        }

        return [$clauses === [] ? '' : ' WHERE '.implode(' AND ', $clauses), $values];
    }

    /**
     * A run as its row describes it.
     *
     * @param  array<string, mixed>  $row
     */
    private function run(array $row): Run
    {
        $name = (string) $row['trigger_name'];
        $trigger = match (TriggerType::from((string) $row['trigger_type'])) {
            TriggerType::Action => Trigger::action($name),
            TriggerType::Schedule => Trigger::schedule($name),
            TriggerType::Command => Trigger::command($name),
            TriggerType::Manual => Trigger::manual(),
            TriggerType::Mission => Trigger::mission($name),
            TriggerType::Evaluation => Trigger::evaluation($name),
        };
        $utc = new DateTimeZone('UTC');

        return Run::restore(
            (string) $row['id'],
            (string) $row['agent_id'],
            $trigger,
            IdempotencyKey::fromString((string) $row['idempotency_key']),
            Json::decode((string) $row['inputs']),
            $row['initiated_by'] === null ? null : (int) $row['initiated_by'],
            RunStatus::from((string) $row['status']),
            Money::micros((int) $row['cost']),
            (int) $row['steps'],
            new DateTimeImmutable((string) $row['queued_at'], $utc),
            new DateTimeImmutable((string) $row['changed_at'], $utc),
            $row['reason'] === null ? null : (string) $row['reason'],
            (int) $row['revision'],
            (bool) $row['dry_run'],
            (bool) $row['delegated'],
        );
    }

    /**
     * A reason often quotes an error, which may hold bytes the database refuses:
     * the run must still end. Cut so that it fits its column.
     */
    private function text(string $value): string
    {
        [$clean] = Json::decode(Json::encode([$value]));

        return mb_substr((string) $clean, 0, self::REASON_LENGTH);
    }

    /**
     * A moment as stored.
     */
    private function utc(DateTimeImmutable $at): string
    {
        return $at->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
