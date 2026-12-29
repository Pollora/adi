<?php

declare(strict_types=1);

use Pollora\Adi\AgentBuilder;
use Pollora\Adi\AgentRegistry;
use Pollora\Adi\Application\ExecuteRun;
use Pollora\Adi\Application\StartRun;
use Pollora\Adi\Attributes\DryRun;
use Pollora\Adi\Domain\Agent\Trigger;
use Pollora\Adi\Domain\Port\Simulation;
use Pollora\Adi\Domain\Port\ToolGateway;
use Pollora\Adi\Domain\Run\IdempotencyKey;
use Pollora\Adi\Domain\Run\Run;
use Pollora\Adi\Domain\Run\RunStatus;
use Pollora\Adi\Domain\Tool\ToolCall;
use Pollora\Adi\Domain\Tool\ToolResult;
use Pollora\Adi\Tests\Fixtures\RunDoubles;

beforeEach(function (): void {
    $this->doubles = new RunDoubles;
    $this->agents = new AgentRegistry;
    $this->builder = (new AgentBuilder('writer'))->instructions('Write.')->uses('site/read', 'site/write', 'site/delete');
    $this->agents->add($this->builder);

    $this->gateway = new class($this->doubles) implements Simulation, ToolGateway
    {
        /** @var list<string> */
        public array $simulated = [];

        public function __construct(private readonly RunDoubles $doubles) {}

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
            $this->simulated[] = $call->ability.'@'.$call->position.':'.$call->index;

            return ToolResult::success($call, ['proposed' => true]);
        }
    };

    $this->start = fn (bool $dryRun = false): ?Run => (new StartRun($this->agents, $this->doubles, $this->doubles, $this->doubles))
        ->start('writer', Trigger::manual(), ['post' => 1], dryRun: $dryRun);

    $this->execute = function (Run $run): Run {
        (new ExecuteRun(
            $this->agents, $this->doubles, $this->doubles, $this->doubles, $this->doubles, $this->doubles, $this->gateway, $this->doubles, $this->doubles, $this->doubles, $this->doubles->approvals,
        ))->execute($run->id);

        return $this->doubles->runs[$run->id];
    };
    $this->doubles->answers = [RunDoubles::says('', new ToolCall('1', 'site/read'), new ToolCall('2', 'site/write'), new ToolCall('3', 'site/delete')), RunDoubles::says()];
});

it('simulates the writes of a run asked to, without waiting for anyone, and still reads', function (): void {
    $run = ($this->execute)(($this->start)(true));

    expect($run->status)->toBe(RunStatus::Completed)
        ->and($run->dryRun)->toBeTrue()
        ->and($this->doubles->executed)->toBe(['site/read'])
        ->and($this->gateway->simulated)->toBe(['site/write@1:1', 'site/delete@1:2']);
});

it('keeps a run a simulation when it was queued as one, and simulates when the agent is told to since', function (bool $queuedDry): void {
    if (! $queuedDry) {
        $queued = ($this->start)();
        $this->builder->dryRun();
    } else {
        $this->builder->dryRun();
        $queued = ($this->start)();
        $this->builder->dryRun(false);
    }

    ($this->execute)($queued);

    expect($this->doubles->executed)->toBe(['site/read']);
})->with(['queued as one' => true, 'told since' => false]);

it('does not take a simulation for the work it simulates, nor the other way round', function (): void {
    $simulation = ($this->start)(true);
    $real = ($this->start)();

    expect($simulation)->not->toBeNull()
        ->and($real)->not->toBeNull()
        ->and($real->dryRun)->toBeFalse()
        ->and(($this->start)(true))->toBeNull()
        ->and($real->key->value)->toBe(IdempotencyKey::for('writer', Trigger::manual(), inputs: ['post' => 1])->value);
});

it('is declared with an attribute', function (): void {
    $agent = new AgentBuilder('rehearsal');
    (new DryRun)->applyTo($agent);

    expect($agent->instructions('Try.')->build()->policy->dryRun)->toBeTrue();
});
