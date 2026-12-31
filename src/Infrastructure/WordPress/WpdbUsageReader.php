<?php

declare(strict_types=1);

namespace Pollora\Adi\Infrastructure\WordPress;

use DateTimeImmutable;
use DateTimeZone;
use Pollora\Adi\Domain\Agent\TriggerType;
use Pollora\Adi\Domain\Exception\RunStoreException;
use Pollora\Adi\Domain\Port\UsageReader;
use Pollora\Adi\Domain\Run\RunEventType;
use Pollora\Adi\Domain\Run\RunStatus;
use Pollora\Adi\Domain\Usage\UsageRow;
use wpdb;

/**
 * Runs are counted by the database. Costs and decisions come from the journal,
 * read in batches: a failed call that was billed is there, not on the run.
 */
final readonly class WpdbUsageReader implements UsageReader
{
    /**
     * @param  int  $batch  Events read at a time.
     */
    public function __construct(private wpdb $database, private int $batch = 2000) {}

    /**
     * {@inheritDoc}
     */
    public function between(DateTimeImmutable $from, DateTimeImmutable $until): array
    {
        $utc = new DateTimeZone('UTC');
        $period = [$from->setTimezone($utc)->format('Y-m-d H:i:s'), $until->setTimezone($utc)->format('Y-m-d H:i:s')];
        $rows = [];
        $this->countRuns($rows, ...$period);
        $this->countEvents($rows, ...$period);
        ksort($rows);

        return array_values($rows);
    }

    /**
     * @param  array<string, UsageRow>  $rows
     */
    private function countRuns(array &$rows, string $from, string $until): void
    {
        $groups = $this->read((string) $this->database->prepare(
            'SELECT agent_id, IF(trigger_type = %s, trigger_name, %s) AS mission, status, COUNT(*) AS runs FROM %i WHERE queued_at >= %s AND queued_at < %s AND dry_run = 0 AND trigger_type <> %s GROUP BY agent_id, mission, status',
            TriggerType::Mission->value,
            '',
            (new RunSchema($this->database))->runs(),
            $from,
            $until,
            TriggerType::Evaluation->value,
        ));

        foreach ($groups as $group) {
            $status = RunStatus::from((string) $group['status']);
            $runs = (int) $group['runs'];
            $this->add(
                $rows,
                (string) $group['agent_id'],
                (string) $group['mission'],
                runs: $runs,
                completed: $status === RunStatus::Completed ? $runs : 0,
                failed: in_array($status, [RunStatus::Failed, RunStatus::TimedOut], true) ? $runs : 0,
                finished: $status->isFinal() ? $runs : 0,
            );
        }
    }

    /**
     * @param  array<string, UsageRow>  $rows
     */
    private function countEvents(array &$rows, string $from, string $until): void
    {
        $schema = new RunSchema($this->database);
        $last = 0;

        do {
            $events = $this->read((string) $this->database->prepare(
                'SELECT e.id, e.type, e.details, r.agent_id, IF(r.trigger_type = %s, r.trigger_name, %s) AS mission, (r.dry_run = 1 OR r.trigger_type = %s) AS test FROM %i e INNER JOIN %i r ON r.id = e.run_id WHERE r.queued_at >= %s AND r.queued_at < %s AND e.type IN (%s, %s) AND e.id > %d ORDER BY e.id LIMIT %d',
                TriggerType::Mission->value,
                '',
                TriggerType::Evaluation->value,
                $schema->events(),
                $schema->runs(),
                $from,
                $until,
                RunEventType::ModelCalled->value,
                RunEventType::ApprovalDecided->value,
                $last,
                $this->batch,
            ));

            foreach ($events as $event) {
                $last = (int) $event['id'];
                $details = Json::decode((string) $event['details']);
                $test = (int) $event['test'] === 1;
                $agent = (string) $event['agent_id'];
                $mission = (string) $event['mission'];

                if ($event['type'] === RunEventType::ModelCalled->value) {
                    $cost = is_int($details['cost'] ?? null) ? $details['cost'] : 0;
                    $this->add($rows, $agent, $mission, cost: $test ? 0 : $cost, testCost: $test ? $cost : 0);
                } elseif (! $test) {
                    $asProposed = ($details['approved'] ?? false) === true && ! isset($details['edited']);
                    $this->add($rows, $agent, $mission, decisions: 1, approved: (int) $asProposed);
                }
            }
        } while (count($events) === $this->batch);
    }

    /**
     * @param  array<string, UsageRow>  $rows
     */
    private function add(array &$rows, string $agent, string $mission, int $runs = 0, int $completed = 0, int $failed = 0, int $finished = 0, int $decisions = 0, int $approved = 0, int $cost = 0, int $testCost = 0): void
    {
        $key = $agent."\0".$mission;
        $rows[$key] = ($rows[$key] ?? new UsageRow($agent, $mission))->plus($runs, $completed, $failed, $finished, $decisions, $approved, $cost, $testCost);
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
