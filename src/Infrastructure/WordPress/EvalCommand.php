<?php

declare(strict_types=1);

namespace Pollora\Adi\Infrastructure\WordPress;

use Closure;
use Pollora\Adi\AgentRegistry;
use Pollora\Adi\Application\EvaluateAgent;
use Pollora\Adi\Domain\Evaluation\Dataset;
use Pollora\Adi\Domain\Evaluation\EvaluationReport;
use Pollora\Adi\Domain\Exception\EvaluationException;
use Pollora\Adi\Domain\Model\ModelRef;
use Pollora\Adi\Domain\Money;
use Pollora\Adi\Domain\Port\ModelRouter;
use Pollora\Adi\EvaluationRegistry;
use Throwable;

/**
 * `wp adi eval <agent>`: runs its reference cases and reports quality and cost by model.
 */
final readonly class EvalCommand
{
    private const string CLI = 'WP_CLI';

    /**
     * @param  Closure(): EvaluateAgent  $evaluation
     * @param  Closure(): ModelRouter  $router  The routing of the site, for the model used when none is named.
     */
    public function __construct(
        private AgentRegistry $agents,
        private EvaluationRegistry $datasets,
        private Closure $evaluation,
        private Closure $router,
    ) {}

    /**
     * Call once when your code boots. Does nothing outside WP-CLI.
     */
    public function register(): void
    {
        $this->cli('add_command', 'adi eval', $this);
    }

    /**
     * Run the reference cases of an agent, and compare models on them.
     *
     * Cases are dry runs: nothing is written to the site. Calls are real and billed,
     * and count in the budgets. Give `--user` so that the agent reads what that person may.
     *
     * ## OPTIONS
     *
     * <agent>
     * : Id of the agent.
     *
     * [--dataset=<name>]
     * : Which of its datasets.
     * ---
     * default: default
     * ---
     *
     * [--models=<list>]
     * : Models to compare, as provider/model separated by commas. The one the agent uses, when left out.
     *
     * [--max-cost=<amount>]
     * : No further case is started once this is spent, in the site's budget currency.
     * ---
     * default: 1
     * ---
     *
     * [--min-score=<percent>]
     * : Fail the command when a model scores under this, or did not run every case.
     *
     * ## EXAMPLES
     *
     *     wp adi eval alt-writer --models=anthropic/claude-haiku-4-5,anthropic/claude-sonnet-4-6 --user=editor
     *
     * @param  list<string>  $arguments
     * @param  array<string, string|bool>  $options
     */
    public function __invoke(array $arguments, array $options = []): void
    {
        $agent = $arguments[0] ?? '';
        $minimum = isset($options['min-score']) ? (float) $options['min-score'] : null;
        $short = [];

        try {
            $name = (string) ($options['dataset'] ?? 'default');
            $dataset = $this->datasets->find($agent, $name);

            if (! $dataset instanceof Dataset || $dataset->cases() === []) {
                throw EvaluationException::unknownDataset($agent, $name);
            }

            $cap = Money::of((float) ($options['max-cost'] ?? 1));
            $user = get_current_user_id();
            $spent = Money::zero();

            foreach ($this->models($agent, (string) ($options['models'] ?? '')) as $model) {
                // One cap for the whole command, whatever the number of models.
                $left = $cap->isGreaterThan($spent) ? $cap->minus($spent) : Money::zero();
                $report = ($this->evaluation)()->evaluate($dataset, $model, $left, $user > 0 ? $user : null);
                $spent = $spent->plus(Money::micros($report->cost));
                $this->cli('line', self::line($report));

                if ($report->ran < $report->cases || ($minimum !== null && $report->score * 100 < $minimum)) {
                    $short[] = $report->model;
                }
            }
        } catch (Throwable $error) {
            $this->cli('error', $error->getMessage());

            return;
        }

        if ($minimum !== null && $short !== []) {
            $this->cli('error', 'Below what was asked: '.implode(', ', $short).'.');

            return;
        }

        $this->cli('success', sprintf('Spent %.4f.', $spent->micros / 1_000_000));
    }

    /**
     * @return list<ModelRef>
     *
     * @throws EvaluationException
     */
    private function models(string $agent, string $named): array
    {
        $models = [];

        foreach (array_filter(array_map(trim(...), explode(',', $named))) as $name) {
            $parts = explode('/', $name, 2);
            $models[] = new ModelRef($parts[0], $parts[1] ?? '');
        }

        if ($models !== []) {
            return $models;
        }

        $current = ($this->router)()->candidates($this->agents->get($agent)->profile);

        return $current === [] ? throw EvaluationException::noModel($agent) : [$current[0]];
    }

    private static function line(EvaluationReport $report): string
    {
        return sprintf(
            '%s  score %d%%  passed %d/%d  cost %.4f  %ds%s',
            $report->model,
            (int) round($report->score * 100),
            $report->passed,
            $report->cases,
            $report->cost / 1_000_000,
            $report->seconds,
            $report->stopped === '' ? '' : sprintf('  (%d not run: %s)', $report->cases - $report->ran, $report->stopped),
        );
    }

    /**
     * Call WP-CLI, when it is there.
     */
    private function cli(string $method, mixed ...$arguments): void
    {
        $callable = [self::CLI, $method];

        if (is_callable($callable)) {
            call_user_func_array($callable, $arguments);
        }
    }
}
