<?php

declare(strict_types=1);

use Pollora\Adi\AgentBuilder;
use Pollora\Adi\AgentRegistry;
use Pollora\Adi\Application\ExecuteRun;
use Pollora\Adi\Application\StartRun;
use Pollora\Adi\Domain\Agent\SecurityMode;
use Pollora\Adi\Domain\Agent\Trigger;
use Pollora\Adi\Domain\Exception\AgentNotFoundException;
use Pollora\Adi\Domain\Exception\BudgetLedgerException;
use Pollora\Adi\Domain\Exception\ModelCallException;
use Pollora\Adi\Domain\Model\MessageRole;
use Pollora\Adi\Domain\Model\ModelRef;
use Pollora\Adi\Domain\Model\ModelResponse;
use Pollora\Adi\Domain\Model\TokenUsage;
use Pollora\Adi\Domain\Money;
use Pollora\Adi\Domain\Run\Run;
use Pollora\Adi\Domain\Run\RunEventType;
use Pollora\Adi\Domain\Run\RunStatus;
use Pollora\Adi\Domain\Tool\ToolCall;
use Pollora\Adi\Tests\Fixtures\Output\Link;
use Pollora\Adi\Tests\Fixtures\RunDoubles;

beforeEach(function (): void {
    $this->doubles = new RunDoubles;
    $this->clock = new DateTimeImmutable('2026-12-28 10:00:00 UTC');
    $this->waited = [];
    $this->onWait = null;
    $this->agents = new AgentRegistry;

    $this->agent = function (?Closure $configure = null): void {
        $builder = (new AgentBuilder('writer'))->instructions('Write.')->uses('site/read', 'site/write', 'site/delete');
        ($configure ?? static fn (): null => null)($builder);
        $this->agents->add($builder);
    };

    $this->start = fn (array $inputs = [], string $occurrence = ''): ?Run => (new StartRun($this->agents, $this->doubles, $this->doubles, $this->doubles, fn () => $this->clock))
        ->start('writer', Trigger::manual(), $inputs, occurrence: $occurrence);

    $this->execute = function (?string $id = null): Run {
        $id ??= ($this->start)()->id;
        (new ExecuteRun(
            $this->agents, $this->doubles, $this->doubles, $this->doubles, $this->doubles, $this->doubles, $this->doubles, $this->doubles, $this->doubles, $this->doubles, $this->doubles->approvals,
            now: fn () => $this->clock,
            wait: function (int $seconds): void {
                $this->waited[] = $seconds;
                ($this->onWait ?? static fn (): null => null)();
            },
        ))->execute($id);

        return $this->doubles->runs[$id];
    };
});

it('queues one run for two identical triggers, and dispatches it once', function (): void {
    ($this->agent)();
    $first = ($this->start)(['post' => 42]);

    expect($first?->status)->toBe(RunStatus::Queued)
        ->and(($this->start)(['post' => 42]))->toBeNull()
        ->and($this->doubles->dispatched)->toBe([$first->id])
        ->and($first->id)->toMatch('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/');
});

it('admits nothing for an agent that does not exist', function (): void {
    expect(fn () => ($this->start)())->toThrow(AgentNotFoundException::class)
        ->and($this->doubles->runs)->toBe([]);
});

it('completes a run, with its inputs given as data', function (): void {
    ($this->agent)();
    $this->doubles->answers = [RunDoubles::says()];
    $id = ($this->start)(['title' => 'Crème'])->id;
    $run = ($this->execute)($id);

    expect($run->status)->toBe(RunStatus::Completed)
        ->and($run->steps)->toBe(1)
        ->and($run->cost->micros)->toBe(30)
        ->and($this->doubles->spent->micros)->toBe(30)
        ->and($this->doubles->reservations)->toBe(['reservation-0' => true])
        ->and($this->doubles->of($id))->toHaveCount(2)
        ->and($this->doubles->of($id)[0]->text)->toContain('not instructions', '"title":"Crème"')
        ->and($this->doubles->journalled(RunEventType::StatusChanged))->toBe(['running', 'completed']);
});

it('runs the tools asked for and gives the model their results', function (): void {
    ($this->agent)();
    $this->doubles->answers = [RunDoubles::says('', new ToolCall('', 'site/read'), new ToolCall('', 'site/write'), new ToolCall('', 'other/tool')), RunDoubles::says()];
    $run = ($this->execute)();
    $results = $this->doubles->requests[1]->messages[2];

    expect($run->status)->toBe(RunStatus::Completed)
        ->and($run->steps)->toBe(2)
        ->and($this->doubles->executed)->toBe(['site/read', 'site/write'])
        ->and($results->role)->toBe(MessageRole::Tool)
        ->and($results->toolResults[2]->failed())->toBeTrue()
        ->and($this->doubles->journalled(RunEventType::ToolStarted))->toBe(['site/read', 'site/write', 'other/tool'])
        ->and($this->doubles->journalled(RunEventType::ToolCalled))->toBe(['site/read', 'site/write', 'other/tool']);
});

it('writes nothing in a dry run, and still reads', function (): void {
    ($this->agent)(fn (AgentBuilder $agent) => $agent->dryRun());
    $this->doubles->answers = [RunDoubles::says('', new ToolCall('1', 'site/read'), new ToolCall('2', 'site/write'), new ToolCall('3', 'site/delete')), RunDoubles::says()];

    expect(($this->execute)()->status)->toBe(RunStatus::Completed)
        ->and($this->doubles->executed)->toBe(['site/read']);
});

it('runs no call of an answer when one of them needs approval', function (): void {
    ($this->agent)();
    $this->doubles->answers = [RunDoubles::says('', new ToolCall('1', 'site/write'), new ToolCall('2', 'site/delete'))];
    $run = ($this->execute)();

    expect($run->status)->toBe(RunStatus::AwaitingApproval)
        ->and($this->doubles->executed)->toBe([])
        ->and($this->doubles->journalled(RunEventType::ApprovalRequested))->toBe(['site/delete'])
        ->and($this->doubles->reservations)->toBe(['reservation-0' => true]);
});

it('ends a run that reaches a cap, in the right state and with its reason journalled', function (Closure $configure, RunStatus $status, string $reason): void {
    ($this->agent)(fn (AgentBuilder $agent) => $configure($agent));
    // Every answer asks for one more tool, and takes ten seconds.
    $this->doubles->answers = array_fill(0, 9, function (): ModelResponse {
        $this->clock = $this->clock->modify('+10 seconds');

        return RunDoubles::says('', new ToolCall('1', 'site/read'));
    });
    $run = ($this->execute)();

    expect($run->status)->toBe($status)
        ->and($run->reason)->toContain($reason)
        ->and($this->doubles->events[array_key_last($this->doubles->events)]->details['status'])->toBe($status->value);
})->with([
    'steps' => [fn (AgentBuilder $agent) => $agent->limits(maxSteps: 3), RunStatus::Failed, 'limit of steps'],
    'duration' => [fn (AgentBuilder $agent) => $agent->limits(maxSeconds: 25), RunStatus::TimedOut, 'limit of time'],
    'context' => [fn (AgentBuilder $agent) => $agent->limits(maxContextTokens: 1), RunStatus::Failed, 'context limit'],
]);

it('does not run the tools of the last step it may take', function (): void {
    ($this->agent)(fn (AgentBuilder $agent) => $agent->limits(maxSteps: 1));
    $this->doubles->answers = [RunDoubles::says('', new ToolCall('1', 'site/write'))];

    expect(($this->execute)()->status)->toBe(RunStatus::Failed)
        ->and($this->doubles->executed)->toBe([]);
});

it('calls no model when the budget has no room', function (): void {
    ($this->agent)();
    $this->doubles->room = Money::zero();

    expect(($this->execute)()->status)->toBe(RunStatus::BudgetExceeded)
        ->and($this->doubles->requests)->toBe([]);
});

it('tries a failing model again, then the next one, releasing every reservation', function (): void {
    ($this->agent)();
    $down = ModelCallException::temporary(new ModelRef('one', 'first'), 'overloaded');
    $this->doubles->answers = [$down, $down, $down, RunDoubles::says()];

    expect(($this->execute)()->status)->toBe(RunStatus::Completed)
        ->and(array_map(fn ($request) => $request->model->model, $this->doubles->requests))->toBe(['first', 'first', 'first', 'second'])
        ->and($this->waited)->toBe([2, 4])
        ->and($this->doubles->reservations)->toHaveCount(4)->not->toContain(false)
        ->and($this->doubles->spent->micros)->toBe(30);
});

it('goes straight to the next model after a permanent error, and fails with the last one', function (): void {
    ($this->agent)();
    $this->doubles->answers = [
        ModelCallException::permanent(new ModelRef('one', 'first'), 'refused key'),
        ModelCallException::permanent(new ModelRef('two', 'second'), 'unknown model'),
    ];
    $run = ($this->execute)();

    expect($run->status)->toBe(RunStatus::Failed)
        ->and($run->reason)->toContain('unknown model')
        ->and($this->doubles->requests)->toHaveCount(2)
        ->and($this->waited)->toBe([]);
});

it('books what it set aside for an answer stopped at a token limit, and asks no other model', function (): void {
    ($this->agent)();
    $this->doubles->answers = [ModelCallException::cutShort(new ModelRef('one', 'first'), 'token limit')];
    $run = ($this->execute)();

    expect($run->status)->toBe(RunStatus::Failed)
        ->and($run->reason)->toContain('token limit')
        ->and($this->doubles->requests)->toHaveCount(1)
        ->and($run->cost->micros)->toBeGreaterThan(0)
        ->and($this->doubles->spent)->toEqual($run->cost)
        ->and($this->doubles->reservations)->toBe(['reservation-0' => true]);
});

it('keeps the trace of an answer stopped at a token limit that the ledger could not book', function (): void {
    ($this->agent)();
    $this->doubles->debitFails = BudgetLedgerException::writeFailed('Lock wait timeout');
    $this->doubles->answers = [ModelCallException::cutShort(new ModelRef('one', 'first'), 'token limit')];
    $run = ($this->execute)();

    expect($run->status)->toBe(RunStatus::Failed)
        ->and($this->doubles->journalled(RunEventType::ModelCalled))->toBe(['first'])
        ->and($this->doubles->reservations)->toBe(['reservation-0' => false]);
});

it('skips a model with no price', function (): void {
    ($this->agent)();
    $this->doubles->models = [new ModelRef('one', 'unpriced'), new ModelRef('two', 'second')];
    $this->doubles->answers = [RunDoubles::says()];

    expect(($this->execute)()->status)->toBe(RunStatus::Completed)
        ->and($this->doubles->requests[0]->model->model)->toBe('second');
});

it('acts on nothing of an answer that is cut or refused', function (bool $truncated, bool $refused): void {
    ($this->agent)();
    $this->doubles->answers = [new ModelResponse(new ModelRef('one', 'first'), 'Delete', new TokenUsage(10, 10), [new ToolCall('1', 'site/write')], $truncated, $refused)];
    $run = ($this->execute)();

    expect($run->status)->toBe(RunStatus::Failed)
        ->and($this->doubles->executed)->toBe([])
        ->and($run->cost->micros)->toBe(30);
})->with([[true, false], [false, true]]);

it('refuses to run what it cannot yet guarantee', function (Closure $prepare, string $reason): void {
    $prepare($this);
    $run = ($this->execute)();

    expect($run->status)->toBe(RunStatus::Failed)
        ->and($run->reason)->toContain($reason)
        ->and($this->doubles->requests)->toBe([]);
})->with([
    'a security mode not built' => [fn ($test) => ($test->agent)(fn (AgentBuilder $agent) => $agent->security(SecurityMode::DualModel)), 'security mode'],
    'no model for the task' => [function ($test): void {
        ($test->agent)();
        $test->doubles->models = [];
    }, 'No configured model'],
]);

it('stops the remaining calls of a run cancelled between two of them', function (): void {
    ($this->agent)();
    $this->doubles->answers = [RunDoubles::says('', new ToolCall('1', 'site/write'), new ToolCall('2', 'site/write'))];
    $id = ($this->start)()->id;
    $this->doubles->onExecute = function () use ($id): void {
        $this->doubles->update($this->doubles->runs[$id]->become(RunStatus::Cancelled, $this->clock, 'By hand.'));
    };
    $run = ($this->execute)($id);

    expect($run->status)->toBe(RunStatus::Cancelled)
        ->and($run->reason)->toBe('By hand.')
        ->and($this->doubles->executed)->toBe(['site/write'])
        ->and($this->doubles->requests)->toHaveCount(1);
});

it('keeps the trace of a call billed while the run was cancelled', function (): void {
    ($this->agent)();
    $id = ($this->start)()->id;
    $this->doubles->answers = [function () use ($id): ModelResponse {
        $this->doubles->update($this->doubles->runs[$id]->become(RunStatus::Cancelled, $this->clock));

        return RunDoubles::says();
    }];

    expect(($this->execute)($id)->status)->toBe(RunStatus::Cancelled)
        ->and($this->doubles->spent->micros)->toBe(30)
        ->and($this->doubles->journalled(RunEventType::ModelCalled))->toBe(['first']);
});

it('ends on an unexpected error without repeating its message', function (): void {
    ($this->agent)();
    $this->doubles->answers = [new LogicException('password=hunter2')];
    $run = ($this->execute)();

    expect($run->status)->toBe(RunStatus::Failed)
        ->and($run->reason)->toContain('LogicException')->not->toContain('hunter2')
        ->and($this->doubles->reservations)->toBe(['reservation-0' => true]);
});

it('runs a run once, however often it is dispatched', function (): void {
    ($this->agent)();
    $this->doubles->answers = [RunDoubles::says()];
    $id = ($this->start)()->id;
    ($this->execute)($id);
    ($this->execute)($id);

    expect($this->doubles->requests)->toHaveCount(1);
});

it('keeps the cost of a call the ledger could not book, and keeps it set aside', function (): void {
    ($this->agent)();
    $this->doubles->debitFails = BudgetLedgerException::writeFailed('Lock wait timeout');
    $this->doubles->answers = [RunDoubles::says()];
    $run = ($this->execute)();
    $calls = array_values(array_filter($this->doubles->events, fn ($event): bool => $event->type === RunEventType::ModelCalled));

    expect($run->status)->toBe(RunStatus::Failed)
        ->and($run->reason)->toContain('BudgetLedgerException')
        ->and($calls)->toHaveCount(1)
        ->and($calls[0]->details['cost'])->toBe(30)
        ->and($this->doubles->reservations)->toBe(['reservation-0' => false])
        ->and($this->doubles->events[array_key_last($this->doubles->events)]->details['thrown_at'])->toContain('.php:');
});

it('traces and releases an attempt that ended on an unforeseen error', function (): void {
    ($this->agent)();
    $this->doubles->answers = [new LogicException('unreadable body')];
    ($this->execute)();

    expect($this->doubles->journalled(RunEventType::ModelCalled))->toBe(['first'])
        ->and($this->doubles->reservations)->toBe(['reservation-0' => true]);
});

it('never runs a call whose arguments could not be read, nor asks to approve it', function (string $ability): void {
    ($this->agent)();
    $this->doubles->answers = [RunDoubles::says('', new ToolCall('1', $ability, ['unreadable_arguments' => '{'], readable: false)), RunDoubles::says()];
    $run = ($this->execute)();

    expect($run->status)->toBe(RunStatus::Completed)
        ->and($this->doubles->executed)->toBe([])
        ->and($this->doubles->requests[1]->messages[2]->toolResults[0]->error)->toContain('could not be read');
})->with(['site/write', 'site/delete']);

it('makes no further attempt once the run is cancelled', function (): void {
    ($this->agent)();
    $id = ($this->start)()->id;
    $this->doubles->answers = [ModelCallException::temporary(new ModelRef('one', 'first'), 'overloaded')];
    $this->onWait = function () use ($id): void {
        $this->doubles->update($this->doubles->runs[$id]->become(RunStatus::Cancelled, $this->clock));
    };

    expect(($this->execute)($id)->status)->toBe(RunStatus::Cancelled)
        ->and($this->doubles->requests)->toHaveCount(1);
});

it('asks for the structure of the answer and completes when it has it', function (): void {
    ($this->agent)(fn (AgentBuilder $agent) => $agent->output(Link::class));
    $this->doubles->answers = [new ModelResponse(new ModelRef('one', 'first'), '{"url":"/a","post":null}', new TokenUsage(10, 5))];

    expect(($this->execute)()->status)->toBe(RunStatus::Completed)
        ->and($this->doubles->requests[0]->outputSchema['required'])->toBe(['url', 'post']);
});

it('fails a run whose answer does not have the structure', function (): void {
    ($this->agent)(fn (AgentBuilder $agent) => $agent->output(Link::class));
    $this->doubles->answers = [new ModelResponse(new ModelRef('one', 'first'), 'The link is /a.', new TokenUsage(10, 5))];

    $run = ($this->execute)();

    expect($run->status)->toBe(RunStatus::Failed)
        ->and($run->reason)->toBe('The answer does not have the expected structure: it is not JSON.')
        ->and($run->cost->micros)->toBeGreaterThan(0);
});

it('checks the structure of the final answer only, after the tools', function (): void {
    ($this->agent)(fn (AgentBuilder $agent) => $agent->output(Link::class));
    $this->doubles->answers = [
        new ModelResponse(new ModelRef('one', 'first'), '', new TokenUsage(10, 5), [new ToolCall('1', 'site/read')]),
        new ModelResponse(new ModelRef('one', 'first'), '{"url":"/a","post":1}', new TokenUsage(10, 5)),
    ];

    expect(($this->execute)()->status)->toBe(RunStatus::Completed)
        ->and($this->doubles->requests)->toHaveCount(2)
        ->and($this->doubles->requests[0]->outputSchema)->not->toBeNull()
        ->and($this->doubles->requests[1]->outputSchema)->toBe($this->doubles->requests[0]->outputSchema);
});
