<?php

declare(strict_types=1);

use Pollora\Adi\AgentBuilder;
use Pollora\Adi\AgentRegistry;
use Pollora\Adi\Application\ExecuteRun;
use Pollora\Adi\Application\StartRun;
use Pollora\Adi\Domain\Agent\AgentBudget;
use Pollora\Adi\Domain\Agent\ModelTier;
use Pollora\Adi\Domain\Agent\OnExceed;
use Pollora\Adi\Domain\Agent\TaskProfile;
use Pollora\Adi\Domain\Agent\Trigger;
use Pollora\Adi\Domain\Exception\BudgetExceededException;
use Pollora\Adi\Domain\Model\ModelPrice;
use Pollora\Adi\Domain\Model\ModelRef;
use Pollora\Adi\Domain\Money;
use Pollora\Adi\Domain\Port\ModelRouter;
use Pollora\Adi\Domain\Port\PricingSource;
use Pollora\Adi\Domain\Run\IdempotencyKey;
use Pollora\Adi\Domain\Run\Run;
use Pollora\Adi\Domain\Run\RunStatus;
use Pollora\Adi\Testing\InMemoryBudgetLedger;
use Pollora\Adi\Tests\Fixtures\RunDoubles;

beforeEach(function (): void {
    $this->doubles = new RunDoubles;
    $this->agents = new AgentRegistry;
    $this->clock = new DateTimeImmutable('2026-12-28 10:00:00 UTC');

    // One model per tier: the expert and standard ones cost a hundred times the small one.
    $router = new class implements ModelRouter
    {
        public function candidates(TaskProfile $profile): array
        {
            return [new ModelRef('one', $profile->tier->value)];
        }
    };
    $prices = new class implements PricingSource
    {
        public function priceOf(ModelRef $model): ModelPrice
        {
            $million = $model->model === ModelTier::Small->value ? 1 : 100;

            return new ModelPrice(Money::of($million), Money::of($million));
        }
    };

    $this->run = function (OnExceed $onExceed) use ($router, $prices): Run {
        $this->agents->add((new AgentBuilder('writer'))->instructions('Write.')->budget(onExceed: $onExceed));
        $run = (new StartRun($this->agents, $this->doubles, $this->doubles, $this->doubles, fn () => $this->clock))->start('writer', Trigger::manual());
        (new ExecuteRun(
            $this->agents, $this->doubles, $this->doubles, $this->doubles, $router, $this->doubles, $this->doubles, $this->doubles, $prices, $this->doubles, $this->doubles->approvals,
            now: fn () => $this->clock,
        ))->execute($run->id);

        return $this->doubles->runs[$run->id];
    };
    // Room for a call to the small model, none for the others.
    $this->doubles->room = Money::of(0.05);
});

it('carries on with a cheaper model when the agent is set to downgrade', function (): void {
    $this->doubles->answers = [RunDoubles::says()];

    expect(($this->run)(OnExceed::Downgrade)->status)->toBe(RunStatus::Completed)
        ->and(array_map(static fn ($request) => $request->model->model, $this->doubles->requests))->toBe(['small']);
});

it('ends over budget when no cheaper model fits either', function (): void {
    $this->doubles->room = Money::zero();

    expect(($this->run)(OnExceed::Downgrade)->status)->toBe(RunStatus::BudgetExceeded)
        ->and($this->doubles->requests)->toBe([]);
});

it('stops without looking at a cheaper model when the agent is set to stop', function (): void {
    expect(($this->run)(OnExceed::Stop)->status)->toBe(RunStatus::BudgetExceeded)
        ->and($this->doubles->requests)->toBe([]);
});

it('still stops at the cap of a run when there is no monthly one to warn about', function (): void {
    $ledger = new InMemoryBudgetLedger;
    $budget = new AgentBudget(perRun: Money::of(1), onExceed: OnExceed::Alert);
    $run = Run::queue('r', 'writer', Trigger::manual(), IdempotencyKey::for('writer', Trigger::manual()), $this->clock);

    expect(fn () => $ledger->reserve($run, $budget, Money::of(2)))->toThrow(BudgetExceededException::class);
});
