<?php

declare(strict_types=1);

namespace Pollora\Adi\Infrastructure\WordPress;

use DateTimeImmutable;
use DateTimeZone;
use Pollora\Adi\Domain\Exception\RunStoreException;
use Pollora\Adi\Domain\Insights\RunFacts;
use Pollora\Adi\Domain\Port\RunFactReader;
use Pollora\Adi\Domain\Run\RunEvent;
use Pollora\Adi\Domain\Run\RunEventType;
use wpdb;

/**
 * The facts of many runs, in two queries.
 */
final readonly class WpdbRunFacts implements RunFactReader
{
    public function __construct(private wpdb $database) {}

    /**
     * {@inheritDoc}
     */
    public function since(DateTimeImmutable $since, int $limit): array
    {
        $schema = new RunSchema($this->database);
        $utc = new DateTimeZone('UTC');
        $runs = $this->read((string) $this->database->prepare(
            'SELECT id, agent_id, cost FROM %i WHERE queued_at >= %s AND dry_run = 0 ORDER BY queued_at DESC, id LIMIT %d',
            $schema->runs(),
            $since->setTimezone($utc)->format('Y-m-d H:i:s'),
            $limit,
        ));

        if ($runs === []) {
            return [];
        }

        $ids = array_column($runs, 'id');
        $types = [RunEventType::StatusChanged->value, RunEventType::ModelCalled->value, RunEventType::ApprovalRequested->value, RunEventType::ApprovalDecided->value];
        $rows = $this->read((string) $this->database->prepare(
            'SELECT run_id, type, happened_at, details FROM %i WHERE run_id IN ('.implode(', ', array_fill(0, count($ids), '%s')).') AND type IN (%s, %s, %s, %s) ORDER BY id',
            $schema->events(),
            ...$ids,
            ...$types,
        ));
        $events = [];

        foreach ($rows as $row) {
            /** @var array<string, mixed> $details */
            $details = Json::decode((string) $row['details']);
            $events[(string) $row['run_id']][] = new RunEvent((string) $row['run_id'], RunEventType::from((string) $row['type']), new DateTimeImmutable((string) $row['happened_at'], $utc), $details);
        }

        return array_map(static fn (array $run): RunFacts => new RunFacts((string) $run['agent_id'], (int) $run['cost'], $events[(string) $run['id']] ?? []), $runs);
    }

    /**
     * @return list<array<string, mixed>>
     *
     * @throws RunStoreException
     */
    private function read(string $query): array
    {
        $rows = $this->database->get_results($query, ARRAY_A);

        if ($this->database->last_error !== '') {
            throw RunStoreException::readFailed($this->database->last_error);
        }

        /** @var list<array<string, mixed>> $rows */
        return array_values((array) $rows);
    }
}
