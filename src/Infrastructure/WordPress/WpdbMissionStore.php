<?php

declare(strict_types=1);

namespace Pollora\Adi\Infrastructure\WordPress;

use DateTimeImmutable;
use DateTimeZone;
use Pollora\Adi\Domain\Exception\MissionException;
use Pollora\Adi\Domain\Mission\MissionRun;
use Pollora\Adi\Domain\Mission\MissionStatus;
use Pollora\Adi\Domain\Mission\StepKind;
use Pollora\Adi\Domain\Mission\StepState;
use Pollora\Adi\Domain\Mission\StepStatus;
use Pollora\Adi\Domain\Port\MissionStore;
use Throwable;
use wpdb;

/**
 * One row per mission in the table of MissionSchema.
 */
final readonly class WpdbMissionStore implements MissionStore
{
    private const string DATE = 'Y-m-d H:i:s';

    private const array OVER = ['completed', 'failed', 'cancelled'];

    public function __construct(private wpdb $database) {}

    /**
     * {@inheritDoc}
     */
    public function add(MissionRun $run): void
    {
        $written = $this->database->insert($this->table(), [
            'id' => $run->id,
            'status' => $run->status->value,
            'revision' => $run->revision,
            'record' => $this->record($run),
            'created_at' => $this->date($run->createdAt),
            'changed_at' => $this->date($run->changedAt),
        ]);

        if ($written === false) {
            throw MissionException::storage($this->database->last_error);
        }
    }

    /**
     * {@inheritDoc}
     */
    public function find(string $id): ?MissionRun
    {
        $row = $this->database->get_row($this->database->prepare('SELECT * FROM %i WHERE id = %s', $this->table(), $id), ARRAY_A);
        $this->checked();

        return is_array($row) ? $this->read($row) : null;
    }

    /**
     * {@inheritDoc}
     */
    public function update(MissionRun $run): ?MissionRun
    {
        $next = $run->atRevision($run->revision + 1);
        $written = $this->database->update(
            $this->table(),
            ['status' => $next->status->value, 'revision' => $next->revision, 'record' => $this->record($next), 'changed_at' => $this->date($next->changedAt)],
            ['id' => $run->id, 'revision' => $run->revision],
        );

        if ($written === false) {
            throw MissionException::storage($this->database->last_error);
        }

        return $written === 1 ? $next : null;
    }

    /**
     * {@inheritDoc}
     */
    public function holding(string $runId): ?string
    {
        // The id of a run is a UUID: found in a record, it names one of its steps.
        $id = $this->database->get_var($this->database->prepare(
            'SELECT id FROM %i WHERE status NOT IN (%s, %s, %s) AND record LIKE %s LIMIT 1',
            $this->table(),
            ...[...self::OVER, '%'.$this->database->esc_like('"run":"'.$runId.'"').'%'],
        ));
        $this->checked();

        return $id === null ? null : (string) $id;
    }

    /**
     * {@inheritDoc}
     */
    public function open(int $limit, int $offset = 0): array
    {
        $ids = $this->database->get_col($this->database->prepare('SELECT id FROM %i WHERE closed = 0 ORDER BY changed_at, id LIMIT %d OFFSET %d', $this->table(), $limit, $offset));
        $this->checked();

        return array_values(array_map(strval(...), $ids));
    }

    /**
     * {@inheritDoc}
     */
    public function close(string $id): void
    {
        if ($this->database->update($this->table(), ['closed' => 1], ['id' => $id]) === false) {
            throw MissionException::storage($this->database->last_error);
        }
    }

    /**
     * {@inheritDoc}
     */
    public function latest(int $limit, int $offset = 0): array
    {
        $rows = $this->database->get_results($this->database->prepare('SELECT * FROM %i ORDER BY created_at DESC, id LIMIT %d OFFSET %d', $this->table(), $limit, $offset), ARRAY_A);
        $this->checked();

        return array_values(array_map($this->read(...), (array) $rows));
    }

    public function total(): int
    {
        return (int) $this->database->get_var($this->database->prepare('SELECT COUNT(*) FROM %i', $this->table()));
    }

    /**
     * {@inheritDoc}
     */
    public function erase(DateTimeImmutable $endedBefore, int $limit): bool
    {
        $rows = $this->database->get_results($this->database->prepare(
            'SELECT * FROM %i WHERE erased = 0 AND status IN (%s, %s, %s) AND changed_at <= %s LIMIT %d',
            $this->table(),
            ...[...self::OVER, $this->date($endedBefore), $limit],
        ), ARRAY_A);
        $this->checked();

        foreach ((array) $rows as $row) {
            $written = $this->database->update($this->table(), ['record' => $this->record($this->read($row)->erased()), 'erased' => 1], ['id' => $row['id']]);

            if ($written === false) {
                throw MissionException::storage($this->database->last_error);
            }
        }

        return count((array) $rows) >= $limit;
    }

    private function table(): string
    {
        return (new MissionSchema($this->database))->missions();
    }

    private function checked(): void
    {
        if ($this->database->last_error !== '') {
            throw MissionException::storage($this->database->last_error);
        }
    }

    private function date(DateTimeImmutable $at): string
    {
        return $at->setTimezone(new DateTimeZone('UTC'))->format(self::DATE);
    }

    private function record(MissionRun $run): string
    {
        return Json::encode([
            'mission' => $run->missionId,
            'label' => $run->label,
            'by' => $run->initiatedBy,
            'dry_run' => $run->dryRun,
            'delegated' => $run->delegated,
            'reason' => $run->reason,
            'steps' => array_values(array_map(static fn (StepState $step): array => [
                'id' => $step->id,
                'kind' => $step->kind->value,
                'label' => $step->label,
                'agent' => $step->agent,
                'after' => $step->after,
                'question' => $step->question,
                'status' => $step->status->value,
                'run' => $step->runId,
                'inputs' => $step->inputs,
                'result' => $step->result,
                'reason' => $step->reason,
                'decided_by' => $step->decidedBy,
            ], $run->steps)),
        ]);
    }

    /**
     * @param  array<array-key, mixed>  $row
     */
    private function read(array $row): MissionRun
    {
        try {
            $data = Json::decode((string) $row['record']);
            $steps = [];

            foreach ((array) $data['steps'] as $step) {
                $steps[(string) $step['id']] = new StepState(
                    (string) $step['id'],
                    StepKind::from((string) $step['kind']),
                    (string) $step['label'],
                    (string) $step['agent'],
                    array_values(array_map(strval(...), (array) $step['after'])),
                    (string) $step['question'],
                    StepStatus::from((string) $step['status']),
                    $step['run'] === null ? null : (string) $step['run'],
                    (array) $step['inputs'],
                    $step['result'],
                    (string) $step['reason'],
                    $step['decided_by'] === null ? null : (int) $step['decided_by'],
                );
            }

            $utc = new DateTimeZone('UTC');

            return new MissionRun(
                (string) $row['id'],
                (string) $data['mission'],
                (string) $data['label'],
                $steps,
                $data['by'] === null ? null : (int) $data['by'],
                new DateTimeImmutable((string) $row['created_at'], $utc),
                new DateTimeImmutable((string) $row['changed_at'], $utc),
                (bool) $data['dry_run'],
                MissionStatus::from((string) $row['status']),
                (string) $data['reason'],
                (int) $row['revision'],
                (bool) $row['closed'],
                delegated: (bool) ($data['delegated'] ?? false),
            );
        } catch (Throwable $error) {
            throw MissionException::storage($error::class);
        }
    }
}
