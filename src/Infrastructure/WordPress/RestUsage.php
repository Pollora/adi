<?php

declare(strict_types=1);

namespace Pollora\Adi\Infrastructure\WordPress;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Pollora\Adi\AgentRegistry;
use Pollora\Adi\Domain\Access\Capability;
use Pollora\Adi\Domain\Exception\InvalidAgentDefinitionException;
use Pollora\Adi\Domain\Port\UsageReader;
use Pollora\Adi\Domain\Usage\UsageRow;
use Pollora\Adi\MissionRegistry;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * `adi/v1/usage`: by month, what each agent did and cost, inside each mission or
 * outside any. `format=csv` gives the same rows as a file.
 *
 * Months are those of the site, and a run belongs to the month it was started in.
 */
final class RestUsage
{
    /** Months one request may cover. */
    public const int MONTHS = 12;

    private const string MONTH = '^\d{4}-(0[1-9]|1[0-2])$';

    private const array COLUMNS = [
        'month', 'agent', 'agent_label', 'mission', 'runs', 'completed', 'failed', 'finished',
        'decisions', 'approved_as_proposed', 'cost', 'test_cost', 'saved_minutes',
    ];

    private readonly RestRoute $route;

    /**
     * @param  Closure(): UsageReader  $usage
     * @param  DateTimeZone|null  $timezone  The one months are counted in; the site's by default.
     */
    public function __construct(
        private readonly AgentRegistry $agents,
        private readonly MissionRegistry $missions,
        private readonly Closure $usage,
        private readonly ?DateTimeZone $timezone = null,
        AgentAccount $account = new AgentAccount,
    ) {
        $this->route = new RestRoute($account);
    }

    /**
     * Call once when your code boots, in every request.
     */
    public function register(): void
    {
        $month = ['type' => 'string', 'pattern' => self::MONTH];

        $this->route->onInit(function () use ($month): void {
            $this->route->add(WP_REST_Server::READABLE, '/usage', Capability::View, $this->show(...), [
                'from' => $month,
                'to' => $month,
                'format' => ['type' => 'string', 'enum' => ['json', 'csv'], 'default' => 'json'],
            ]);
        });

        add_filter('rest_pre_serve_request', $this->serve(...), 10, 3);
    }

    /**
     * WordPress would send the file as a JSON string.
     */
    private function serve(bool $served, mixed $result, WP_REST_Request $request): bool
    {
        if ($served || $request->get_route() !== '/'.RestRoute::NAMESPACE.'/usage' || $request->get_param('format') !== 'csv') {
            return $served;
        }

        $body = $result instanceof WP_REST_Response && $result->get_status() === 200 ? $result->get_data() : null;

        if (! is_string($body)) {
            return $served;
        }

        echo $body; // phpcs:ignore -- a CSV file, not a page.

        return true;
    }

    /**
     * @param  WP_REST_Request<array<string, mixed>>  $request
     */
    private function show(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $zone = $this->timezone ?? wp_timezone();
        $current = (new DateTimeImmutable('now', $zone))->format('Y-m');
        $to = (string) ($request->get_param('to') ?? $current);
        $from = (string) ($request->get_param('from') ?? $to);
        $first = new DateTimeImmutable($from.'-01 00:00:00', $zone);
        $months = [];

        for ($start = $first; $start->format('Y-m') <= $to && count($months) <= self::MONTHS; $start = $start->modify('+1 month')) {
            $months[] = $start;
        }

        if ($months === [] || count($months) > self::MONTHS) {
            return new WP_Error('adi_invalid_period', sprintf('Ask for 1 to %d months, in order.', self::MONTHS), ['status' => 400]);
        }

        $rows = [];

        foreach ($months as $start) {
            foreach (($this->usage)()->between($start, $start->modify('+1 month')) as $row) {
                $rows[] = $this->row($start->format('Y-m'), $row);
            }
        }

        if ($request->get_param('format') !== 'csv') {
            return new WP_REST_Response(['from' => $from, 'to' => $to, 'rows' => $rows]);
        }

        return new WP_REST_Response($this->csv($rows), 200, [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => sprintf('attachment; filename="adi-usage-%s-%s.csv"', $from, $to),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function row(string $month, UsageRow $row): array
    {
        $label = $row->agentId;
        $minutes = null;

        try {
            if ($this->agents->has($row->agentId)) {
                $agent = $this->agents->get($row->agentId);
                $label = $agent->label;
                $minutes = $agent->minutesSaved;
            }
        } catch (InvalidAgentDefinitionException) {
            // Its cost is still owed: the row stays, under its id.
        }

        return [
            'month' => $month,
            'agent' => $row->agentId,
            'agent_label' => $label,
            'mission' => $row->mission === '' ? null : $row->mission,
            'mission_label' => $row->mission === '' ? null : ($this->missions->all()[$row->mission]->label ?? $row->mission),
            'runs' => $row->runs,
            'completed' => $row->completed,
            'failed' => $row->failed,
            'finished' => $row->finished,
            'decisions' => $row->decisions,
            'approved' => $row->approved,
            'cost_micros' => $row->cost,
            'test_cost_micros' => $row->testCost,
            'saved_minutes' => $minutes === null ? null : $minutes * $row->completed,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function csv(array $rows): string
    {
        $lines = [self::line(self::COLUMNS)];

        foreach ($rows as $row) {
            $lines[] = self::line([
                $row['month'], $row['agent'], $row['agent_label'], $row['mission'], $row['runs'], $row['completed'],
                $row['failed'], $row['finished'], $row['decisions'], $row['approved'],
                number_format($row['cost_micros'] / 1_000_000, 6, '.', ''),
                number_format($row['test_cost_micros'] / 1_000_000, 6, '.', ''),
                $row['saved_minutes'],
            ]);
        }

        return implode('', $lines);
    }

    /**
     * @param  list<mixed>  $cells
     */
    private static function line(array $cells): string
    {
        return implode(',', array_map(static function (mixed $cell): string {
            $text = is_scalar($cell) ? (string) $cell : '';

            // A spreadsheet runs what starts like a formula, and a label is written by people.
            if (preg_match('/^[=+\-@\t\r]/', $text) === 1) {
                $text = "'".$text;
            }

            return preg_match('/[",\r\n]/', $text) === 1 ? '"'.str_replace('"', '""', $text).'"' : $text;
        }, $cells))."\r\n";
    }
}
