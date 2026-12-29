<?php

declare(strict_types=1);

use Pollora\Adi\AgentBuilder;
use Pollora\Adi\AgentRegistry;
use Pollora\Adi\Application\ExecuteRun;
use Pollora\Adi\Application\StartRun;
use Pollora\Adi\Application\StopAgents;
use Pollora\Adi\Domain\Agent\Trigger;
use Pollora\Adi\Domain\Exception\AgentNotFoundException;
use Pollora\Adi\Domain\Exception\AgentStoppedException;
use Pollora\Adi\Domain\Model\ModelRef;
use Pollora\Adi\Domain\Model\ModelResponse;
use Pollora\Adi\Domain\Model\TokenUsage;
use Pollora\Adi\Domain\Run\RunEventType;
use Pollora\Adi\Domain\Run\RunStatus;
use Pollora\Adi\Domain\Tool\ToolCall;
use Pollora\Adi\Tests\Fixtures\RunDoubles;

beforeEach(function (): void {
    $this->doubles = new RunDoubles;
    $this->clock = new DateTimeImmutable('2026-12-28 10:00:00 UTC');
    $this->agents = new AgentRegistry;
    $this->agents->add((new AgentBuilder('writer'))->instructions('Write.')->uses('site/read'));
    $this->agents->add((new AgentBuilder('other'))->instructions('Other.'));

    $this->start = fn (string $agent, string $occurrence = '') => (new StartRun($this->agents, $this->doubles, $this->doubles, $this->doubles, fn () => $this->clock))
        ->start($agent, Trigger::manual(), occurrence: $occurrence);
    $this->execute = fn (string $id) => (new ExecuteRun(
        $this->agents, $this->doubles, $this->doubles, $this->doubles, $this->doubles, $this->doubles, $this->doubles, $this->doubles, $this->doubles, $this->doubles, $this->doubles->approvals,
        now: fn () => $this->clock,
    ))->execute($id);
    $this->switch = fn (): StopAgents => new StopAgents($this->agents, $this->doubles, $this->doubles, $this->doubles, fn () => $this->clock);
    $this->status = fn (string $id): RunStatus => $this->doubles->runs[$id]->status;
});

it('cancels the queued runs of the agent it stops, and only those', function (): void {
    $first = ($this->start)('writer', 'a');
    $second = ($this->start)('writer', 'b');
    $other = ($this->start)('other');

    expect(($this->switch)()->stop('writer'))->toBe(2)
        ->and(($this->status)($first->id))->toBe(RunStatus::Cancelled)
        ->and(($this->status)($second->id))->toBe(RunStatus::Cancelled)
        ->and($this->doubles->runs[$first->id]->reason)->toBe('Stopped by the kill switch.')
        ->and($this->doubles->journalled(RunEventType::StatusChanged))->toBe(['cancelled', 'cancelled'])
        ->and(($this->status)($other->id))->toBe(RunStatus::Queued);
});

it('cancels every waiting run, one awaiting approval included', function (): void {
    $waiting = ($this->start)('writer');
    $this->doubles->runs[$waiting->id] = $waiting->become(RunStatus::AwaitingApproval, $this->clock);
    $other = ($this->start)('other');

    expect(($this->switch)()->stop())->toBe(2)
        ->and(($this->status)($waiting->id))->toBe(RunStatus::Cancelled)
        ->and(($this->status)($other->id))->toBe(RunStatus::Cancelled);
});

it('refuses new runs until the agent is resumed', function (): void {
    ($this->switch)()->stop('writer');

    expect(fn () => ($this->start)('writer'))->toThrow(AgentStoppedException::class)
        ->and($this->doubles->runs)->toBe([])
        ->and(($this->start)('other'))->not->toBeNull();

    ($this->switch)()->resume('writer');

    expect(($this->start)('writer'))->not->toBeNull();
});

it('keeps an agent stopped by name when all the others are resumed', function (): void {
    ($this->switch)()->stop('writer');
    ($this->switch)()->stop();
    ($this->switch)()->resume();

    expect(fn () => ($this->start)('writer'))->toThrow(AgentStoppedException::class)
        ->and(($this->start)('other'))->not->toBeNull();
});

it('refuses to stop an agent that does not exist', function (): void {
    expect(fn () => ($this->switch)()->stop('writter'))->toThrow(AgentNotFoundException::class)
        ->and($this->doubles->stopped)->toBe([]);
});

it('ends without a model call a run queued as the stop was asked', function (): void {
    $run = ($this->start)('writer');
    $this->doubles->stop('writer');

    ($this->execute)($run->id);

    expect(($this->status)($run->id))->toBe(RunStatus::Cancelled)
        ->and($this->doubles->requests)->toBe([]);
});

it('stops a running run before its next tool call, the cost kept', function (): void {
    $run = ($this->start)('writer');
    $this->doubles->answers = [function (): ModelResponse {
        $this->doubles->stop();

        return new ModelResponse(new ModelRef('one', 'first'), '', new TokenUsage(10, 10), [new ToolCall('1', 'site/read')]);
    }];

    ($this->execute)($run->id);

    expect(($this->status)($run->id))->toBe(RunStatus::Cancelled)
        ->and($this->doubles->runs[$run->id]->reason)->toBe('Stopped by the kill switch.')
        ->and($this->doubles->runs[$run->id]->cost->micros)->toBeGreaterThan(0)
        ->and($this->doubles->requests)->toHaveCount(1)
        ->and($this->doubles->journalled(RunEventType::ToolStarted))->toBe([]);
});

it('does not set aside for approval a run stopped during the model call', function (): void {
    $this->agents = new AgentRegistry;
    $this->agents->add((new AgentBuilder('writer'))->instructions('Write.')->uses('site/write')->requiresApproval());
    $run = ($this->start)('writer');
    $this->doubles->answers = [function (): ModelResponse {
        ($this->switch)()->stop('writer');

        return new ModelResponse(new ModelRef('one', 'first'), '', new TokenUsage(10, 10), [new ToolCall('1', 'site/write')]);
    }];

    ($this->execute)($run->id);

    expect(($this->status)($run->id))->toBe(RunStatus::Cancelled)
        ->and($this->doubles->runs[$run->id]->cost->micros)->toBeGreaterThan(0)
        ->and($this->doubles->journalled(RunEventType::ApprovalRequested))->toBe([]);
});
