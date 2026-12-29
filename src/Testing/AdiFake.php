<?php

declare(strict_types=1);

namespace Pollora\Adi\Testing;

use Closure;
use PHPUnit\Framework\Assert;
use Pollora\Adi\AgentRegistry;
use Pollora\Adi\Application\DecideApproval;
use Pollora\Adi\Application\ExecuteRun;
use Pollora\Adi\Application\SettleRun;
use Pollora\Adi\Application\StartRun;
use Pollora\Adi\Attributes\Agent;
use Pollora\Adi\BaseAgent;
use Pollora\Adi\Domain\Agent\Trigger;
use Pollora\Adi\Domain\Approval\Approval;
use Pollora\Adi\Domain\Model\ModelPrice;
use Pollora\Adi\Domain\Model\ModelRequest;
use Pollora\Adi\Domain\Money;
use Pollora\Adi\Domain\Run\Run;
use Pollora\Adi\Domain\Tool\ToolEffect;
use ReflectionClass;

/**
 * Runs agents for a test: the real runtime, on a model that answers what was
 * written in advance, abilities that never run and stores kept in memory.
 *
 * Built by Adi::fake(). Assertions need PHPUnit, which Pest brings.
 */
final class AdiFake
{
    private readonly InMemoryRunStore $runs;

    private readonly InMemoryRunJournal $journal;

    private readonly InMemoryConversationStore $conversations;

    private readonly InMemoryApprovalStore $approvals;

    private readonly InMemoryBudgetLedger $ledger;

    private readonly FakeModelGateway $models;

    private readonly FakeToolGateway $tools;

    private readonly FakeSite $site;

    /** @var list<FakeUsageException> */
    private array $errors = [];

    /** @var array<string, string> Agent of each run made. */
    private array $made = [];

    /**
     * @param  list<FakeResponse>  $responses  One for each call the model will get, in order.
     * @param  ModelPrice|null  $price  Price of the fake model: 3 in and 15 out per million tokens by default.
     */
    public function __construct(private readonly AgentRegistry $agents, array $responses = [], ?ModelPrice $price = null)
    {
        $this->runs = new InMemoryRunStore;
        $this->journal = new InMemoryRunJournal;
        $this->conversations = new InMemoryConversationStore;
        $this->approvals = new InMemoryApprovalStore($this->runs);
        $this->ledger = new InMemoryBudgetLedger;
        $this->models = new FakeModelGateway($responses, $this->errors);
        $this->tools = new FakeToolGateway($agents, $this->errors);
        $this->site = new FakeSite($price ?? new ModelPrice(Money::of(3), Money::of(15)));
    }

    /**
     * Say what an ability that is not registered does, and what it answers.
     *
     * @param  mixed  $result  What the model reads back; a closure is given the arguments and returns it.
     * @param  bool  $reversible  False for a write the site could not undo, one whose ability
     *                            has no preview(): it then waits for a person.
     * @param  bool|Closure  $publishes  Whether a call publishes, and so waits for a person;
     *                                   a closure is given the arguments and tells.
     */
    public function ability(string $ability, ToolEffect $effect, mixed $result = null, bool $reversible = true, bool|Closure $publishes = false): self
    {
        $this->tools->declare($ability, $effect, $result, $reversible, $publishes);

        return $this;
    }

    /**
     * Run an agent to its end, or until it waits for an approval.
     *
     * No right is checked, neither of the agent nor of who asks, and no input
     * schema: a passing test does not show that the site would allow the call.
     *
     * @param  string  $agent  Its id, or its class.
     * @param  array<array-key, mixed>  $inputs
     *
     * @throws FakeUsageException When the fake was not given what the run needed.
     */
    public function run(string $agent, array $inputs = [], ?int $initiatedBy = null): Run
    {
        $agentId = $this->id($agent);
        $queued = (new StartRun($this->agents, $this->runs, $this->site, $this->site))
            ->start($agentId, Trigger::manual(), $inputs, $initiatedBy, occurrence: (string) count($this->made))
            ?? throw FakeUsageException::duplicateRun($agentId);
        $this->made[$queued->id] = $agentId;

        return $this->carry($queued->id);
    }

    /**
     * Approve every call a run waits for, then carry it on.
     *
     * @throws FakeUsageException
     */
    public function approve(Run $run, int $userId = 1): Run
    {
        foreach ($this->waitedFor($run) as $approval) {
            $this->decisions()->approve($approval->id, $userId);
        }

        return $this->carry($run->id);
    }

    /**
     * Refuse the first call a run waits for, which cancels it.
     *
     * @throws FakeUsageException
     */
    public function refuse(Run $run, int $userId = 1): Run
    {
        $this->decisions()->refuse($this->waitedFor($run)[0]->id, $userId);

        return $this->carry($run->id);
    }

    /**
     * What the model was asked, one entry per call.
     *
     * @return list<ModelRequest>
     */
    public function requests(): array
    {
        return $this->models->requests;
    }

    /**
     * The ability was really asked to act: a refused, unreadable or dry-run call was not.
     *
     * @param  (Closure(array<string, mixed>): bool)|null  $with  Given the arguments of a call, whether it is the expected one.
     */
    public function assertAbilityCalled(string $ability, ?Closure $with = null): void
    {
        $calls = array_filter($this->tools->calls, static fn (array $call): bool => $call['ability'] === $ability && (! $with instanceof Closure || $with($call['arguments'])));

        Assert::assertNotSame([], $calls, sprintf('Ability "%s" was not called%s.', $ability, $with instanceof Closure ? ' with the expected arguments' : ''));
    }

    public function assertAbilityNotCalled(string $ability): void
    {
        Assert::assertNotContains($ability, array_column($this->tools->calls, 'ability'), sprintf('Ability "%s" was called.', $ability));
    }

    /**
     * @param  string  $agent  Its id, or its class.
     * @param  string|null  $ability  One ability in particular.
     */
    public function assertRequestedApproval(string $agent, ?string $ability = null): void
    {
        $agentId = $this->id($agent);
        $asked = false;

        foreach (array_keys($this->made, $agentId, true) as $runId) {
            foreach ($this->approvals->forRun($runId) as $approval) {
                $asked = $asked || $ability === null || $approval->ability === $ability;
            }
        }

        Assert::assertTrue($asked, sprintf('Agent "%s" asked for no approval%s.', $agentId, $ability === null ? '' : " of \"{$ability}\""));
    }

    /**
     * No ability that writes, destroys or does not say was asked to act.
     */
    public function assertNothingWritten(): void
    {
        $written = array_values(array_column(
            array_filter($this->tools->calls, static fn (array $call): bool => $call['effect'] !== ToolEffect::Reads),
            'ability',
        ));

        Assert::assertSame([], $written, 'Abilities that may write were called: '.implode(', ', $written).'.');
    }

    /**
     * Money was set aside, and no run ever had this much committed, spent and reserved together.
     */
    public function assertBudgetReserved(float $lessThan): void
    {
        $peaks = $this->ledger->peaks();

        Assert::assertNotSame([], $peaks, 'No budget was reserved.');

        foreach ($peaks as $peak) {
            Assert::assertLessThan(Money::of($lessThan)->micros, $peak->micros, sprintf('A run committed %.6f, not less than %.6f.', $peak->micros / 1_000_000, $lessThan));
        }
    }

    private function carry(string $runId): Run
    {
        (new ExecuteRun(
            $this->agents,
            $this->runs,
            $this->journal,
            $this->conversations,
            $this->site,
            $this->models,
            $this->tools,
            $this->ledger,
            $this->site,
            $this->site,
            $this->approvals,
            wait: static function (int $seconds): void {},
        ))->execute($runId);

        // The run swallowed it: the test must hear of it.
        if ($this->errors !== []) {
            throw $this->errors[0];
        }

        $run = $this->runs->find($runId);
        assert($run instanceof Run);

        return $run;
    }

    private function decisions(): DecideApproval
    {
        return new DecideApproval($this->runs, $this->journal, $this->approvals, $this->site, new SettleRun($this->runs, $this->journal, $this->approvals, $this->site));
    }

    /**
     * @return non-empty-list<Approval>
     *
     * @throws FakeUsageException
     */
    private function waitedFor(Run $run): array
    {
        $waiting = array_values(array_filter($this->approvals->forRun($run->id), static fn (Approval $approval): bool => $approval->approved === null));

        return $waiting === [] ? throw FakeUsageException::nothingPending($run->id) : $waiting;
    }

    /**
     * The id of an agent given by id or by class, declaring the class if nobody did.
     *
     * @throws FakeUsageException
     */
    private function id(string $agent): string
    {
        // A declared id first: class names ignore case, and "generator" is also a class of PHP.
        if ($this->agents->has($agent) || ! class_exists($agent)) {
            return $agent;
        }

        $attribute = (new ReflectionClass($agent))->getAttributes(Agent::class)[0] ?? null;

        if (! is_subclass_of($agent, BaseAgent::class) || $attribute === null) {
            throw FakeUsageException::unknownAgentClass($agent);
        }

        $this->agents->addClass($agent);

        return $attribute->newInstance()->id;
    }
}
