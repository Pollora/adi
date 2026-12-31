<?php

declare(strict_types=1);

use Pollora\Adi\AgentBuilder;
use Pollora\Adi\AgentRegistry;
use Pollora\Adi\Application\EvaluateAgent;
use Pollora\Adi\Application\ExecuteRun;
use Pollora\Adi\Application\StartRun;
use Pollora\Adi\Domain\Change\Change;
use Pollora\Adi\Domain\Evaluation\EvaluationReport;
use Pollora\Adi\Domain\Evaluation\Expectation;
use Pollora\Adi\Domain\Evaluation\Outcome;
use Pollora\Adi\Domain\Model\ModelRef;
use Pollora\Adi\Domain\Model\ModelRequest;
use Pollora\Adi\Domain\Model\ModelResponse;
use Pollora\Adi\Domain\Money;
use Pollora\Adi\Domain\Port\EvaluationStore;
use Pollora\Adi\Domain\Port\Simulation;
use Pollora\Adi\Domain\Port\ToolGateway;
use Pollora\Adi\Domain\Run\Run;
use Pollora\Adi\Domain\Tool\ToolCall;
use Pollora\Adi\Domain\Tool\ToolResult;
use Pollora\Adi\EvaluationRegistry;
use Pollora\Adi\Infrastructure\Evaluation\NeuronAnswerChecker;
use Pollora\Adi\Infrastructure\Evaluation\NoDispatch;
use Pollora\Adi\Infrastructure\Routing\ConfiguredModelRouter;
use Pollora\Adi\Tests\Fixtures\PendingChangesetsInMemory;
use Pollora\Adi\Tests\Fixtures\RunDoubles;

beforeEach(function (): void {
    $this->doubles = new RunDoubles;
    $this->changes = new PendingChangesetsInMemory;
    $this->agents = new AgentRegistry;
    $this->agents->add((new AgentBuilder('writer'))->instructions('Write.')->uses('site/write'));
    $this->datasets = new EvaluationRegistry;

    $this->saved = new class implements EvaluationStore
    {
        /** @var list<EvaluationReport> */
        public array $reports = [];

        public function save(EvaluationReport $report): void
        {
            $this->reports[] = $report;
        }

        public function latest(): array
        {
            return $this->reports;
        }
    };

    $gateway = new class($this->doubles, $this->changes) implements Simulation, ToolGateway
    {
        public function __construct(private readonly RunDoubles $doubles, private readonly PendingChangesetsInMemory $changes) {}

        public function describe(array $abilities): array
        {
            return $this->doubles->describe($abilities);
        }

        public function execute(ToolCall $call, Run $run): ToolResult
        {
            return $this->doubles->execute($call, $run);
        }

        public function simulate(ToolCall $call, Run $run): ToolResult
        {
            $this->changes->propose($run->id, $call, 0, new Change('post', '1', [], ['title' => 'New']));

            return ToolResult::success($call, ['proposed' => true]);
        }
    };

    /** @var array<string, list<string>> $providers */
    $this->providers = [];
    $this->evaluate = function (string $model = 'one/first', float $cap = 1.0) use ($gateway): EvaluationReport {
        [$provider, $name] = explode('/', $model);

        return (new EvaluateAgent(
            $this->agents,
            new StartRun($this->agents, $this->doubles, new NoDispatch, $this->doubles),
            function (?ModelRef $pinned) use ($gateway): ExecuteRun {
                $router = $pinned instanceof ModelRef
                    ? ConfiguredModelRouter::only($pinned, $this->providers)
                    : $this->doubles;

                return new ExecuteRun($this->agents, $this->doubles, $this->doubles, $this->doubles, $router, $this->doubles, $gateway, $this->doubles, $this->doubles, $this->doubles, $this->doubles->approvals);
            },
            $this->doubles,
            $this->doubles,
            $this->changes,
            new NeuronAnswerChecker,
            $this->saved,
        ))->evaluate($this->datasets->find('writer'), new ModelRef($provider, $name), Money::of($cap));
    };

    $this->asked = fn (): array => array_map(static fn (ModelRequest $request): string => $request->model->provider.'/'.$request->model->model, $this->doubles->requests);
});

it('runs every case on each model compared, writes nothing and leaves no proposal', function (): void {
    $this->datasets->dataset('writer')
        ->case('one', ['post' => 1], [Expectation::contains('garden'), Expectation::length(1, 20), Expectation::proposes('site/write')])
        ->case('two', ['post' => 2], [Expectation::matches('/^A /'), Expectation::that('is short', static fn (Outcome $outcome): bool => strlen($outcome->answer) < 5)]);
    $this->doubles->answers = [
        RunDoubles::says('', new ToolCall('1', 'site/write')), RunDoubles::says('A Garden'), RunDoubles::says('A wall'),
        RunDoubles::says('A garden'), RunDoubles::says('Sea'),
    ];

    $first = ($this->evaluate)('one/first');
    $second = ($this->evaluate)('two/second');

    expect([$first->ran, $first->passed, $first->cost])->toBe([2, 1, 90])
        ->and($first->score)->toBe(0.75)
        ->and([$second->ran, $second->passed])->toBe([2, 0])
        ->and(($this->asked)())->toBe(['one/first', 'one/first', 'one/first', 'two/second', 'two/second'])
        ->and($this->doubles->runs)->toHaveCount(4)
        ->and($this->doubles->executed)->toBe([])
        ->and($this->changes->discarded)->toBe([0])
        ->and($this->saved->reports)->toHaveCount(2);
});

it('starts no case once the cap is spent', function (): void {
    $this->datasets->dataset('writer')->case('one', [1], [Expectation::json()])->case('two', [2], [Expectation::json()]);
    $this->doubles->answers = [RunDoubles::says('{}')];

    $report = ($this->evaluate)(cap: 0.00003);

    expect([$report->cases, $report->ran, $report->stopped])->toBe([2, 1, 'The cost cap was reached.'])
        ->and($this->doubles->requests)->toHaveCount(1);
});

it('gives no score, and keeps no report, to a provider the data of the agent may not reach', function (): void {
    $this->datasets->dataset('writer')->case('one', [], [Expectation::json()]);
    $this->providers = ['internal' => ['one']];

    $report = ($this->evaluate)('two/second');

    expect([$report->ran, $report->stopped])->toBe([0, 'No configured model may do this task.'])
        ->and($this->doubles->requests)->toBe([])
        ->and($this->saved->reports)->toBe([]);
});

it('has another model judge an answer, and counts what that costs', function (string $verdict, array $expected): void {
    $this->datasets->dataset('writer')->case('one', [], [Expectation::judged('Is kind.', 0.6)]);
    $this->doubles->answers = [RunDoubles::says('Hello'), RunDoubles::says($verdict)];

    $report = ($this->evaluate)();

    expect([$report->ran, $report->passed, $report->score, $report->cost])->toBe($expected)
        ->and($this->doubles->requests[1]->instructions)->toContain('criteria');
})->with([
    'good enough' => ['{"score":0.8,"reason":"Fine."}', [1, 1, 0.8, 60]],
    'not enough' => ['{"score":0.5,"reason":"Flat."}', [1, 0, 0.5, 60]],
    'no verdict' => ['I like it.', [0, 0, 0.0, 60]],
]);

it('leaves no proposal of a case cut short, and gives it no score', function (): void {
    $this->datasets->dataset('writer')->case('one', [], [Expectation::json()]);
    $this->doubles->answers = [
        RunDoubles::says('', new ToolCall('1', 'site/write')),
        function (): ModelResponse {
            $this->doubles->stop();

            return RunDoubles::says('', new ToolCall('2', 'site/write'));
        },
    ];

    $report = ($this->evaluate)();

    expect($report->ran)->toBe(0)
        ->and($this->changes->discarded)->toBe([0]);
});

it('stops by name on a check that breaks, keeps what ran and leaves no proposal', function (): void {
    $this->datasets->dataset('writer')
        ->case('one', [1], [Expectation::json()])
        ->case('two', [2], [Expectation::that('is fine', static fn (): bool => throw new LogicException('secret'))]);
    $this->doubles->answers = [RunDoubles::says('{}'), RunDoubles::says('', new ToolCall('1', 'site/write')), RunDoubles::says()];

    $report = ($this->evaluate)();

    expect([$report->ran, $report->cost, $report->stopped])->toBe([1, 90, 'The check "is fine" failed (LogicException).'])
        ->and($this->changes->discarded)->toBe([0]);
});
