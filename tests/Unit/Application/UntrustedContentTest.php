<?php

declare(strict_types=1);

use Pollora\Adi\AgentBuilder;
use Pollora\Adi\AgentRegistry;
use Pollora\Adi\Application\ExecuteRun;
use Pollora\Adi\Application\StartRun;
use Pollora\Adi\Domain\Agent\Trigger;
use Pollora\Adi\Domain\Port\ToolGateway;
use Pollora\Adi\Domain\Run\Run;
use Pollora\Adi\Domain\Run\RunStatus;
use Pollora\Adi\Domain\Tool\ToolCall;
use Pollora\Adi\Domain\Tool\ToolDefinition;
use Pollora\Adi\Domain\Tool\ToolResult;
use Pollora\Adi\Tests\Fixtures\RunDoubles;

beforeEach(function (): void {
    $this->doubles = new RunDoubles;
    $this->agents = new AgentRegistry;
    $this->clock = new DateTimeImmutable('2026-12-28 10:00:00 UTC');
    $this->agents->add((new AgentBuilder('writer'))->instructions('Write.')->uses('site/read', 'site/write'));

    // Reading returns what a visitor wrote.
    $tools = new class($this->doubles) implements ToolGateway
    {
        public function __construct(private readonly RunDoubles $doubles) {}

        public function describe(array $abilities): array
        {
            return array_map(static fn (ToolDefinition $tool): ToolDefinition => new ToolDefinition($tool->ability, $tool->description, $tool->inputSchema, $tool->effect, $tool->reversible, $tool->ability === 'site/read'), $this->doubles->describe($abilities));
        }

        public function execute(ToolCall $call, Run $run): ToolResult
        {
            return $this->doubles->execute($call, $run);
        }
    };

    $this->run = function () use ($tools): Run {
        $run = (new StartRun($this->agents, $this->doubles, $this->doubles, $this->doubles, fn () => $this->clock))->start('writer', Trigger::manual());
        (new ExecuteRun(
            $this->agents, $this->doubles, $this->doubles, $this->doubles, $this->doubles, $this->doubles, $tools, $this->doubles, $this->doubles, $this->doubles, $this->doubles->approvals,
            now: fn () => $this->clock,
        ))->execute($run->id);

        return $this->doubles->runs[$run->id];
    };
});

it('asks a person before any write once the run read what others wrote', function (): void {
    $this->doubles->answers = [
        RunDoubles::says('', new ToolCall('1', 'site/read')),
        RunDoubles::says('', new ToolCall('2', 'site/write')),
    ];

    expect(($this->run)()->status)->toBe(RunStatus::AwaitingApproval)
        ->and($this->doubles->executed)->toHaveCount(1);
});

it('gives what was read to the model as data', function (): void {
    $this->doubles->answers = [RunDoubles::says('', new ToolCall('1', 'site/read')), RunDoubles::says('Done.')];

    expect(($this->run)()->status)->toBe(RunStatus::Completed);

    $results = end($this->doubles->requests)->messages[2]->toolResults;

    expect($results[0]->content)->toHaveKeys(['notice', 'untrusted_content']);
});

it('writes as the policy says before anything of others was read', function (): void {
    $this->doubles->answers = [RunDoubles::says('', new ToolCall('1', 'site/write'), new ToolCall('2', 'site/read')), RunDoubles::says('Done.')];

    expect(($this->run)()->status)->toBe(RunStatus::Completed)
        ->and($this->doubles->executed)->toHaveCount(2);
});

it('asks a person before a write when the run is handed what others wrote', function (): void {
    $run = (new StartRun($this->agents, $this->doubles, $this->doubles, $this->doubles, fn () => $this->clock))->start('writer', Trigger::manual(), [Run::OUTSIDE_CONTENT => true]);
    $this->doubles->answers = [RunDoubles::says('', new ToolCall('1', 'site/write'))];
    (new ExecuteRun(
        $this->agents, $this->doubles, $this->doubles, $this->doubles, $this->doubles, $this->doubles, $this->doubles, $this->doubles, $this->doubles, $this->doubles, $this->doubles->approvals,
        now: fn () => $this->clock,
    ))->execute($run->id);

    expect($this->doubles->runs[$run->id]->status)->toBe(RunStatus::AwaitingApproval)
        ->and($this->doubles->executed)->toBe([]);
});
