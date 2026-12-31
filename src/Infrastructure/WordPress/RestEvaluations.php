<?php

declare(strict_types=1);

namespace Pollora\Adi\Infrastructure\WordPress;

use Closure;
use Pollora\Adi\AgentRegistry;
use Pollora\Adi\Domain\Access\Capability;
use Pollora\Adi\Domain\Evaluation\Dataset;
use Pollora\Adi\Domain\Evaluation\EvaluationReport;
use Pollora\Adi\Domain\Exception\InvalidAgentDefinitionException;
use Pollora\Adi\Domain\Port\EvaluationStore;
use Pollora\Adi\EvaluationRegistry;
use WP_REST_Response;
use WP_REST_Server;

/**
 * The declared datasets and the last report of each model, under adi/v1. Nothing
 * is started from here: an evaluation spends money, and runs on the command line.
 */
final class RestEvaluations
{
    private readonly RestRoute $route;

    /**
     * @param  Closure(): EvaluationStore  $reports
     */
    public function __construct(
        private readonly AgentRegistry $agents,
        private readonly EvaluationRegistry $datasets,
        private readonly Closure $reports,
        AgentAccount $account = new AgentAccount,
    ) {
        $this->route = new RestRoute($account);
    }

    /**
     * Call once when your code boots, in every request.
     */
    public function register(): void
    {
        $this->route->onInit(function (): void {
            $this->route->add(WP_REST_Server::READABLE, '/evaluations', Capability::View, $this->show(...));
        });
    }

    private function show(): WP_REST_Response
    {
        return new WP_REST_Response([
            'datasets' => array_map(fn (Dataset $dataset): array => [
                'agent' => $dataset->agentId,
                'label' => $this->label($dataset->agentId),
                'dataset' => $dataset->name,
                'cases' => count($dataset->cases()),
            ], $this->datasets->all()),
            'reports' => array_map(fn (EvaluationReport $report): array => [
                'agent' => $report->agentId,
                'label' => $this->label($report->agentId),
                'dataset' => $report->dataset,
                'model' => $report->model,
                'cases' => $report->cases,
                'ran' => $report->ran,
                'passed' => $report->passed,
                'score' => $report->score,
                'cost_micros' => $report->cost,
                'seconds' => $report->seconds,
                'at' => $report->at->format(DATE_ATOM),
                'stopped' => $report->stopped,
            ], ($this->reports)()->latest()),
        ]);
    }

    private function label(string $agentId): string
    {
        try {
            return $this->agents->has($agentId) ? $this->agents->get($agentId)->label : $agentId;
        } catch (InvalidAgentDefinitionException) {
            return $agentId;
        }
    }
}
