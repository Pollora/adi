<?php

declare(strict_types=1);

namespace Pollora\Adi\Infrastructure\WordPress;

use DateTimeImmutable;
use DateTimeZone;
use Pollora\Adi\Domain\Evaluation\EvaluationReport;
use Pollora\Adi\Domain\Exception\EvaluationException;
use Pollora\Adi\Domain\Port\EvaluationStore;
use wpdb;

/**
 * Keeps the reports in their own table.
 */
final readonly class WpdbEvaluationStore implements EvaluationStore
{
    public function __construct(private wpdb $database) {}

    /**
     * {@inheritDoc}
     */
    public function save(EvaluationReport $report): void
    {
        $saved = $this->database->insert((new RunSchema($this->database))->evaluations(), [
            'agent_id' => $report->agentId,
            'dataset' => $report->dataset,
            'model' => $report->model,
            'cases' => $report->cases,
            'ran' => $report->ran,
            'passed' => $report->passed,
            'score' => (int) round($report->score * 1000),
            'cost' => $report->cost,
            'seconds' => $report->seconds,
            'stopped' => $report->stopped,
            'run_at' => $report->at->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
        ]);

        if ($saved === false) {
            throw EvaluationException::writeFailed($this->database->last_error);
        }
    }

    /**
     * {@inheritDoc}
     */
    public function latest(): array
    {
        $table = (new RunSchema($this->database))->evaluations();
        $rows = $this->database->get_results($this->database->prepare(
            'SELECT * FROM %i WHERE id IN (SELECT MAX(id) FROM %i GROUP BY agent_id, dataset, model) ORDER BY agent_id, dataset, model',
            $table,
            $table,
        ), ARRAY_A);

        if ($this->database->last_error !== '') {
            throw EvaluationException::readFailed($this->database->last_error);
        }

        $utc = new DateTimeZone('UTC');

        return array_values(array_map(static fn (array $row): EvaluationReport => new EvaluationReport(
            (string) $row['agent_id'],
            (string) $row['dataset'],
            (string) $row['model'],
            (int) $row['cases'],
            (int) $row['ran'],
            (int) $row['passed'],
            (int) $row['score'] / 1000,
            (int) $row['cost'],
            (int) $row['seconds'],
            new DateTimeImmutable((string) $row['run_at'], $utc),
            (string) $row['stopped'],
        ), (array) $rows));
    }
}
