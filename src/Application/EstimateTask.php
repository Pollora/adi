<?php

declare(strict_types=1);

namespace Pollora\Adi\Application;

use Pollora\Adi\AgentRegistry;
use Pollora\Adi\Domain\Budget\CostEstimator;
use Pollora\Adi\Domain\Budget\TaskEstimate;
use Pollora\Adi\Domain\Model\ModelPrice;
use Pollora\Adi\Domain\Model\ModelRequest;
use Pollora\Adi\Domain\Money;
use Pollora\Adi\Domain\Port\ModelRouter;
use Pollora\Adi\Domain\Port\PricingSource;
use Pollora\Adi\Domain\Port\RunSearch;
use Pollora\Adi\Domain\Port\ToolGateway;
use Pollora\Adi\Domain\Run\Run;
use Pollora\Adi\Domain\Run\RunFilter;
use Pollora\Adi\Domain\Run\RunStatus;
use Pollora\Adi\Domain\Run\TaskMessage;

/**
 * Prices a task without running it: no model is called and nothing is stored.
 */
final readonly class EstimateTask
{
    /** Past runs the average is taken over. */
    private const int HISTORY = 20;

    public function __construct(
        private AgentRegistry $agents,
        private ModelRouter $router,
        private PricingSource $prices,
        private ToolGateway $tools,
        private RunSearch $runs,
        private int $maxOutputTokens = 4096,
    ) {}

    /**
     * @param  array<array-key, mixed>  $inputs
     */
    public function estimate(string $agentId, array $inputs = []): TaskEstimate
    {
        $agent = $this->agents->get($agentId);
        $model = null;
        $call = null;

        foreach ($this->router->candidates($agent->profile) as $candidate) {
            if (! $this->prices->priceOf($candidate) instanceof ModelPrice) {
                continue;
            }

            $request = new ModelRequest($candidate, $agent->instructions, [TaskMessage::for($inputs)], $this->maxOutputTokens, 60, $this->tools->describe($agent->abilities), $agent->outputSchema?->schema);
            $model = $candidate;
            $call = (new CostEstimator($this->prices))->estimate($request);

            break;
        }

        $past = $this->runs->matching(new RunFilter($agentId, RunStatus::Completed), self::HISTORY, 0);
        $average = $past === [] ? null : Money::micros(intdiv(array_sum(array_map(static fn (Run $run): int => $run->cost->micros, $past)), count($past)));

        return new TaskEstimate($model, $call, $agent->budget->perRun, $average);
    }
}
