<?php

declare(strict_types=1);

namespace Pollora\Adi\Infrastructure\WordPress;

use Closure;
use DateTimeImmutable;
use Pollora\Adi\AgentRegistry;
use Pollora\Adi\Application\ModelInsights;
use Pollora\Adi\Domain\Access\Capability;
use Pollora\Adi\Domain\Exception\InvalidAgentDefinitionException;
use Pollora\Adi\Domain\Insights\ModelFigures;
use Pollora\Adi\Domain\Insights\Suggestion;
use Pollora\Adi\Domain\Insights\SuggestionRules;
use WP_REST_Response;
use WP_REST_Server;

/**
 * How each model does for each agent, and what that suggests, under adi/v1.
 * Read only: nothing here changes what an agent uses.
 */
final class RestInsights
{
    private readonly RestRoute $route;

    /**
     * @param  Closure(): ModelInsights  $insights
     * @param  Closure(): array<string, list<string>>  $tiers  The models of each tier now.
     * @param  int  $days  How far back runs are counted.
     */
    public function __construct(
        private readonly AgentRegistry $agents,
        private readonly Closure $insights,
        private readonly Closure $tiers,
        private readonly int $days = 90,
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
            $this->route->add(WP_REST_Server::READABLE, '/insights', Capability::View, $this->show(...));
        });
    }

    private function show(): WP_REST_Response
    {
        $figures = ($this->insights)()->since(new DateTimeImmutable("-{$this->days} days"));
        $tiers = ($this->tiers)();
        $rules = new SuggestionRules;
        $agents = [];
        $suggestions = [];

        foreach ($this->agents->ids() as $id) {
            try {
                $agent = $this->agents->get($id);
            } catch (InvalidAgentDefinitionException) {
                // The agents screen says why.
                continue;
            }

            $mine = $figures[$id] ?? [];
            $tier = $agent->profile->tier;
            $decisions = array_sum(array_map(static fn (ModelFigures $one): int => in_array($one->model, $tiers[$tier->value] ?? [], true) ? $one->decisions : 0, $mine));
            $agents[] = [
                'agent' => $id,
                'label' => $agent->label,
                'tier' => $tier->value,
                'decisions' => $decisions,
                'models' => array_map(static fn (ModelFigures $one): array => [
                    'model' => $one->model,
                    'runs' => $one->runs,
                    'calls' => $one->calls,
                    'failed_calls' => $one->failedCalls,
                    'decisions' => $one->decisions,
                    'approved' => $one->approved,
                    'average_cost_micros' => $one->runs === 0 ? null : intdiv($one->cost, $one->runs),
                    'average_seconds' => $one->runs === 0 ? null : intdiv($one->seconds, $one->runs),
                ], $mine),
            ];

            foreach ($rules->of($id, $tier, $mine, $tiers) as $suggestion) {
                $suggestions[] = $this->suggested($suggestion, $agent->label);
            }
        }

        return new WP_REST_Response(['days' => $this->days, 'needed' => SuggestionRules::ENOUGH, 'agents' => $agents, 'suggestions' => $suggestions]);
    }

    /**
     * @return array<string, mixed>
     */
    private function suggested(Suggestion $suggestion, string $label): array
    {
        return [
            'type' => $suggestion->type->value,
            'agent' => $suggestion->agentId,
            'label' => $label,
            'tier' => $suggestion->tier->value,
            'to' => $suggestion->to?->value,
            'model' => $suggestion->model,
            'count' => $suggestion->count,
            'of' => $suggestion->of,
        ];
    }
}
