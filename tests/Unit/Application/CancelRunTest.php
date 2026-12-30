<?php

declare(strict_types=1);

use Pollora\Adi\AgentBuilder;
use Pollora\Adi\AgentRegistry;
use Pollora\Adi\Application\CancelRun;
use Pollora\Adi\Application\ExecuteRun;
use Pollora\Adi\Application\StartRun;
use Pollora\Adi\Domain\Agent\Trigger;
use Pollora\Adi\Domain\Exception\ApprovalException;
use Pollora\Adi\Domain\Model\ModelRef;
use Pollora\Adi\Domain\Model\ModelResponse;
use Pollora\Adi\Domain\Model\TokenUsage;
use Pollora\Adi\Domain\Run\RunEventType;
use Pollora\Adi\Domain\Run\RunStatus;
use Pollora\Adi\Domain\Tool\ToolCall;
use Pollora\Adi\Tests\Fixtures\RunDoubles;

beforeEach(function (): void {
    $this->doubles = new RunDoubles;
    $this->clock = new DateTimeImmutable('2026-12-30 10:00:00 UTC');
    $this->agents = new AgentRegistry;
    $this->agents->add((new AgentBuilder('writer'))->instructions('Write.')->uses('site/write'));
    $this->run = (new StartRun($this->agents, $this->doubles, $this->doubles, $this->doubles, fn () => $this->clock))
        ->start('writer', Trigger::manual());
    $this->cancel = fn (int $user = 1) => (new CancelRun($this->doubles, $this->doubles, $this->doubles, fn () => $this->clock))->cancel($this->run->id, $user);
    $this->execute = fn () => (new ExecuteRun(
        $this->agents, $this->doubles, $this->doubles, $this->doubles, $this->doubles, $this->doubles, $this->doubles, $this->doubles, $this->doubles, $this->doubles, $this->doubles->approvals,
        now: fn () => $this->clock,
    ))->execute($this->run->id);
});

it('cancels a waiting run and says who did', function (): void {
    $cancelled = ($this->cancel)();
    $event = $this->doubles->events[count($this->doubles->events) - 1];

    expect($cancelled->status)->toBe(RunStatus::Cancelled)
        ->and($this->doubles->runs[$this->run->id]->status)->toBe(RunStatus::Cancelled)
        ->and($event->type)->toBe(RunEventType::StatusChanged)
        ->and($event->details['by'])->toBe(1);
});

it('stops a run being carried before it writes', function (): void {
    // Cancelled while the model answers.
    $this->doubles->answers = [function (): ModelResponse {
        ($this->cancel)();

        return new ModelResponse(new ModelRef('one', 'first'), '', new TokenUsage(1, 1), [new ToolCall('1', 'site/write', [])]);
    }];

    ($this->execute)();

    expect($this->doubles->runs[$this->run->id]->status)->toBe(RunStatus::Cancelled)
        ->and($this->doubles->executed)->toBe([]);
});

it('refuses a run that is over', function (): void {
    ($this->cancel)();
    ($this->cancel)();
})->throws(ApprovalException::class, 'cannot be cancelled');

it('refuses whoever may not decide', function (): void {
    $this->doubles->withoutRight = [2];

    ($this->cancel)(2);
})->throws(ApprovalException::class, 'no right');
