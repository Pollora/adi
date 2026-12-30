<?php

declare(strict_types=1);

use Pollora\Adi\AgentBuilder;
use Pollora\Adi\AgentRegistry;
use Pollora\Adi\Application\DecideApproval;
use Pollora\Adi\Application\ExecuteRun;
use Pollora\Adi\Application\SettleRun;
use Pollora\Adi\Application\StartRun;
use Pollora\Adi\Application\StopAgents;
use Pollora\Adi\Application\SweepRuns;
use Pollora\Adi\Domain\Agent\Trigger;
use Pollora\Adi\Domain\Approval\Approval;
use Pollora\Adi\Domain\Exception\ApprovalException;
use Pollora\Adi\Domain\Exception\DispatchException;
use Pollora\Adi\Domain\Model\Message;
use Pollora\Adi\Domain\Money;
use Pollora\Adi\Domain\Port\Simulation;
use Pollora\Adi\Domain\Port\ToolGateway;
use Pollora\Adi\Domain\Run\Run;
use Pollora\Adi\Domain\Run\RunEventType;
use Pollora\Adi\Domain\Run\RunStatus;
use Pollora\Adi\Domain\Tool\ToolCall;
use Pollora\Adi\Domain\Tool\ToolResult;
use Pollora\Adi\Tests\Fixtures\RunDoubles;

beforeEach(function (): void {
    $this->doubles = new RunDoubles;
    $this->approvals = $this->doubles->approvals;
    $this->clock = new DateTimeImmutable('2026-12-29 10:00:00 UTC');
    $this->agent = function (bool $everyWrite = false, int $concurrency = 5): void {
        $this->agents = new AgentRegistry;
        $builder = (new AgentBuilder('writer'))->instructions('Write.')->uses('site/read', 'site/write', 'site/delete')->limits(maxConcurrentRuns: $concurrency);
        $this->agents->add($everyWrite ? $builder->requiresApproval() : $builder);
    };
    ($this->agent)();

    $this->run = fn (string $occurrence = ''): Run => (new StartRun($this->agents, $this->doubles, $this->doubles, $this->doubles, fn () => $this->clock))
        ->start('writer', Trigger::manual(), occurrence: $occurrence);
    $this->execute = function (string $id): RunStatus {
        (new ExecuteRun(
            $this->agents, $this->doubles, $this->doubles, $this->doubles, $this->doubles, $this->doubles, $this->doubles, $this->doubles, $this->doubles, $this->doubles, $this->approvals,
            now: fn () => $this->clock,
        ))->execute($id);

        return $this->doubles->runs[$id]->status;
    };
    $this->settlement = fn (): SettleRun => new SettleRun($this->doubles, $this->doubles, $this->approvals, $this->doubles, fn () => $this->clock);
    $this->decide = fn (): DecideApproval => new DecideApproval($this->doubles, $this->doubles, $this->approvals, $this->doubles, ($this->settlement)(), fn () => $this->clock);
    $this->sweep = function (int $secondsLater): void {
        $this->clock = $this->clock->modify("+{$secondsLater} seconds");
        (new SweepRuns($this->agents, $this->doubles, $this->doubles, $this->doubles, ($this->settlement)(), fn () => $this->clock))->sweep();
    };
    $this->pending = fn (): array => $this->approvals->pending(100);
    $this->delete = fn (int $post = 7): ToolCall => new ToolCall('1', 'site/delete', ['id' => $post]);

    // A run stopped on the calls given, and nothing else to say but "Done." once they are made.
    $this->stopped = function (ToolCall ...$calls): Run {
        $this->doubles->answers = [RunDoubles::says('', ...$calls), RunDoubles::says()];
        $run = ($this->run)();
        ($this->execute)($run->id);
        $this->doubles->dispatched = [];

        return $this->doubles->runs[$run->id];
    };
});

it('asks before a destructive call, showing exactly what it would be given', function (): void {
    $run = ($this->stopped)(($this->delete)(7));
    [$request] = ($this->pending)();

    expect($run->status)->toBe(RunStatus::AwaitingApproval)
        ->and($this->doubles->executed)->toBe([])
        ->and($request->ability)->toBe('site/delete')
        ->and($request->arguments)->toBe(['id' => 7])
        ->and($request->approved)->toBeNull();
});

it('carries the run on once the call is approved, and keeps who approved it', function (): void {
    $run = ($this->stopped)(($this->delete)());
    [$request] = ($this->pending)();

    ($this->decide)()->approve($request->id, 3, 'Fine.');
    expect($this->doubles->dispatched)->toBe([$run->id])
        ->and($this->doubles->executed)->toBe([])
        ->and(($this->execute)($run->id))->toBe(RunStatus::Completed)
        ->and($this->doubles->executed)->toBe(['site/delete']);

    $kept = $this->approvals->find($request->id);

    expect($kept?->decidedBy)->toBe(3)
        ->and($kept?->editorialOwner)->toBe(3)
        ->and($kept?->comment)->toBe('Fine.')
        ->and($this->doubles->journalled(RunEventType::ApprovalDecided))->toBe(['site/delete'])
        ->and($this->doubles->conversations[$run->id])->toHaveCount(4);
});

it('makes an approved call once, however often the run is sent', function (): void {
    $run = ($this->stopped)(($this->delete)());
    ($this->decide)()->approve(($this->pending)()[0]->id, 3);

    ($this->execute)($run->id);
    ($this->execute)($run->id);
    ($this->settlement)()->settle($run->id);

    expect($this->doubles->executed)->toBe(['site/delete']);
});

it('does not move a run nobody decided on', function (): void {
    $run = ($this->stopped)(($this->delete)());

    ($this->sweep)(3600);

    expect(($this->execute)($run->id))->toBe(RunStatus::AwaitingApproval)
        ->and($this->doubles->dispatched)->toBe([])
        ->and($this->doubles->executed)->toBe([]);
});

it('makes none of the calls until each one that needs it is approved', function (): void {
    $run = ($this->stopped)(($this->delete)(1), new ToolCall('2', 'site/write', ['title' => 'A']), ($this->delete)(2));
    [$first, $second] = ($this->pending)();

    ($this->decide)()->approve($first->id, 3);

    expect(($this->execute)($run->id))->toBe(RunStatus::AwaitingApproval)
        ->and($this->doubles->dispatched)->toBe([])
        ->and($this->doubles->executed)->toBe([]);

    ($this->decide)()->approve($second->id, 4);

    expect(($this->execute)($run->id))->toBe(RunStatus::Completed)
        ->and($this->doubles->executed)->toBe(['site/delete', 'site/write', 'site/delete']);
});

it('ends the run on a refusal, with nothing made', function (): void {
    $run = ($this->stopped)(($this->delete)(1), ($this->delete)(2));
    [$first, $second] = ($this->pending)();

    ($this->decide)()->refuse($first->id, 3, 'No.');

    expect($this->doubles->runs[$run->id]->status)->toBe(RunStatus::Cancelled)
        ->and($this->doubles->runs[$run->id]->reason)->toBe('A reviewer refused what the agent asked to do.')
        ->and($this->approvals->find($first->id)?->editorialOwner)->toBeNull()
        ->and(($this->pending)())->toBe([])
        ->and(fn () => ($this->decide)()->approve($second->id, 3))->toThrow(ApprovalException::class, 'no longer waits')
        ->and(($this->execute)($run->id))->toBe(RunStatus::Cancelled)
        ->and($this->doubles->executed)->toBe([]);
});

it('keeps the first decision taken on a call', function (): void {
    ($this->stopped)(($this->delete)(1), ($this->delete)(2));
    $first = ($this->pending)()[0];

    ($this->decide)()->approve($first->id, 3);

    expect(fn () => ($this->decide)()->refuse($first->id, 4))->toThrow(ApprovalException::class, 'already decided')
        ->and($this->approvals->find($first->id)?->approved)->toBeTrue();
});

it('takes a decision from a person only', function (int $userId): void {
    ($this->stopped)(($this->delete)());
    $this->doubles->agentUsers = [9];
    $request = ($this->pending)()[0];

    expect(fn () => ($this->decide)()->approve($request->id, $userId))->toThrow(ApprovalException::class, 'person')
        ->and($this->approvals->find($request->id)?->approved)->toBeNull();
})->with([0, -1, 9]);

it('knows no request it did not make', function (): void {
    expect(fn () => ($this->decide)()->approve('nope', 3))->toThrow(ApprovalException::class, 'no approval request');
});

it('asks again at each new destructive call of the same run', function (): void {
    $this->doubles->answers = [RunDoubles::says('', ($this->delete)(1)), RunDoubles::says('', ($this->delete)(2)), RunDoubles::says()];
    $id = ($this->run)()->id;

    ($this->execute)($id);
    ($this->decide)()->approve(($this->pending)()[0]->id, 3);

    expect(($this->execute)($id))->toBe(RunStatus::AwaitingApproval)
        ->and($this->doubles->executed)->toBe(['site/delete'])
        ->and(($this->pending)()[0]->arguments)->toBe(['id' => 2]);

    ($this->decide)()->approve(($this->pending)()[0]->id, 3);

    expect(($this->execute)($id))->toBe(RunStatus::Completed)
        ->and($this->doubles->executed)->toBe(['site/delete', 'site/delete']);
});

it('asks for what the policy came to require while the run waited', function (): void {
    $run = ($this->stopped)(new ToolCall('1', 'site/write', ['title' => 'A']), ($this->delete)());
    ($this->decide)()->approve(($this->pending)()[0]->id, 3);
    ($this->agent)(everyWrite: true);

    expect(($this->execute)($run->id))->toBe(RunStatus::AwaitingApproval)
        ->and($this->doubles->executed)->toBe([])
        ->and(array_map(static fn (Approval $approval): string => $approval->ability, ($this->pending)()))->toBe(['site/write']);
});

it('makes nothing when the call kept is not the one approved', function (): void {
    $run = ($this->stopped)(($this->delete)(7));
    ($this->decide)()->approve(($this->pending)()[0]->id, 3);
    $this->doubles->conversations[$run->id][1] = Message::model('', ($this->delete)(8));

    expect(($this->execute)($run->id))->toBe(RunStatus::Failed)
        ->and($this->doubles->runs[$run->id]->reason)->toContain('no longer matches')
        ->and($this->doubles->executed)->toBe([]);
});

it('fails a run whose waiting calls were not kept', function (): void {
    $run = ($this->stopped)(($this->delete)());
    ($this->decide)()->approve(($this->pending)()[0]->id, 3);
    $this->doubles->conversations[$run->id] = [];

    expect(($this->execute)($run->id))->toBe(RunStatus::Failed)
        ->and($this->doubles->executed)->toBe([]);
});

it('cancels an approved run when its agent was stopped since', function (): void {
    $run = ($this->stopped)(($this->delete)());
    ($this->decide)()->approve(($this->pending)()[0]->id, 3);
    // The switch alone: StopAgents would cancel the run at once.
    $this->doubles->stop('writer');

    expect(($this->execute)($run->id))->toBe(RunStatus::Cancelled)
        ->and($this->doubles->executed)->toBe([]);
});

it('takes no decision on a run the kill switch cancelled', function (): void {
    ($this->stopped)(($this->delete)());
    $request = ($this->pending)()[0];
    (new StopAgents($this->agents, $this->doubles, $this->doubles, $this->doubles, fn () => $this->clock))->stop();

    expect(fn () => ($this->decide)()->approve($request->id, 3))->toThrow(ApprovalException::class, 'no longer waits');
});

it('keeps an approved run waiting while its agent is full, and sends it again', function (): void {
    ($this->agent)(concurrency: 1);
    $run = ($this->stopped)(($this->delete)());
    $busy = ($this->run)('busy');
    $this->doubles->runs[$busy->id] = $busy->become(RunStatus::Running, $this->clock);
    ($this->decide)()->approve(($this->pending)()[0]->id, 3);
    $this->doubles->dispatched = [];

    expect(($this->execute)($run->id))->toBe(RunStatus::AwaitingApproval)
        ->and($this->doubles->executed)->toBe([]);

    ($this->sweep)(301);
    expect($this->doubles->dispatched)->toContain($run->id);

    $this->doubles->runs[$busy->id] = $this->doubles->runs[$busy->id]->become(RunStatus::Completed, $this->clock);

    expect(($this->execute)($run->id))->toBe(RunStatus::Completed);
});

it('sends again an approved run that could not be sent', function (): void {
    $run = ($this->stopped)(($this->delete)());
    $this->doubles->dispatchFails = DispatchException::refused($run->id, 'no scheduler');
    ($this->decide)()->approve(($this->pending)()[0]->id, 3);
    $this->doubles->dispatchFails = null;

    ($this->sweep)(301);

    expect($this->doubles->dispatched)->toBe([$run->id]);
});

it('ends a run whose refusal was written and not acted on', function (): void {
    $run = ($this->stopped)(($this->delete)());
    $this->approvals->decide(($this->pending)()[0]->id, false, 3, $this->clock, '', null);

    ($this->sweep)(301);

    expect($this->doubles->runs[$run->id]->status)->toBe(RunStatus::Cancelled)
        ->and($this->doubles->executed)->toBe([]);
});

it('writes nothing when the budget ran out during the wait', function (): void {
    $run = ($this->stopped)(($this->delete)());
    ($this->decide)()->approve(($this->pending)()[0]->id, 3);
    $this->doubles->room = Money::zero();

    expect(($this->execute)($run->id))->toBe(RunStatus::BudgetExceeded)
        ->and($this->doubles->executed)->toBe([]);
});

it('takes no decision from a person without the right, and leaves the call waiting', function (): void {
    ($this->stopped)(($this->delete)());
    [$request] = ($this->pending)();
    $events = count($this->doubles->events);
    $this->doubles->withoutRight = [5];

    expect(fn () => ($this->decide)()->approve($request->id, 5))->toThrow(ApprovalException::class, 'no right')
        ->and(fn () => ($this->decide)()->refuse($request->id, 5))->toThrow(ApprovalException::class, 'no right')
        ->and(fn () => ($this->decide)()->approve('unknown', 5))->toThrow(ApprovalException::class, 'no right')
        ->and($this->approvals->find($request->id)?->approved)->toBeNull()
        ->and($this->doubles->events)->toHaveCount($events);
});

it('keeps whoever asked for a run from approving it with four eyes, not from refusing it', function (): void {
    $this->doubles->answers = [RunDoubles::says('', ($this->delete)()), RunDoubles::says()];
    $run = (new StartRun($this->agents, $this->doubles, $this->doubles, $this->doubles, fn () => $this->clock))
        ->start('writer', Trigger::manual(), initiatedBy: 5);
    ($this->execute)($run->id);
    [$request] = ($this->pending)();
    $fourEyes = new DecideApproval($this->doubles, $this->doubles, $this->approvals, $this->doubles, ($this->settlement)(), fn () => $this->clock, fourEyes: true);

    expect(fn () => $fourEyes->approve($request->id, 5))->toThrow(ApprovalException::class, 'another person')
        ->and($this->approvals->find($request->id)?->approved)->toBeNull();

    $fourEyes->refuse($request->id, 5);

    expect($this->doubles->runs[$run->id]->status)->toBe(RunStatus::Cancelled);
});

it('lets another person approve with four eyes, and anyone when nobody asked for the run', function (?int $initiator): void {
    $this->doubles->answers = [RunDoubles::says('', ($this->delete)()), RunDoubles::says()];
    $run = (new StartRun($this->agents, $this->doubles, $this->doubles, $this->doubles, fn () => $this->clock))
        ->start('writer', Trigger::manual(), initiatedBy: $initiator);
    ($this->execute)($run->id);
    [$request] = ($this->pending)();

    (new DecideApproval($this->doubles, $this->doubles, $this->approvals, $this->doubles, ($this->settlement)(), fn () => $this->clock, fourEyes: true))
        ->approve($request->id, 6);

    expect($this->approvals->find($request->id)?->approved)->toBeTrue();
})->with(['asked by another' => 5, 'asked by nobody' => null]);

it('runs what a person changed, and says so to the model', function (): void {
    ($this->agent)();
    $call = new ToolCall('1', 'site/delete', ['id' => 1], position: 1, index: 0);
    $approval = Approval::of('run', 1, 0, $call, new DateTimeImmutable);
    $edited = new Approval($approval->id, 'run', 1, 0, $approval->ability, $approval->arguments, $approval->fingerprint, $approval->requestedAt, approved: true, editedArguments: ['id' => 2]);
    $refused = new Approval($approval->id, 'run', 1, 0, $approval->ability, $approval->arguments, $approval->fingerprint, $approval->requestedAt, approved: false, editedArguments: ['id' => 2]);

    expect($edited->approvedCall($call)->arguments)->toBe(['id' => 2])
        ->and($edited->approvedCall($call)->id)->toBe('1')
        ->and($edited->asked($call))->toBeTrue()
        ->and($refused->approvedCall($call))->toBe($call)
        ->and($edited->approvedCall(new ToolCall('1', 'site/delete', ['id' => 3])))->arguments->toBe(['id' => 3]);
});

it('makes the call with the approved arguments, records them and tells the model', function (): void {
    $run = ($this->stopped)(($this->delete)());
    [$request] = ($this->pending)();
    $this->approvals->decide($request->id, true, 3, new DateTimeImmutable, '', 3, ['id' => 9]);
    $this->doubles->onExecute = function (ToolCall $call) use (&$made): void {
        $made = $call->arguments;
    };

    expect(($this->execute)($run->id))->toBe(RunStatus::Completed)
        ->and($made)->toBe(['id' => 9])
        ->and($this->doubles->conversations[$run->id][2]->toolResults[0]->content['note'])->toContain('changed its arguments', '{"id":9}')
        ->and($this->approvals->find($request->id)?->arguments)->toBe(['id' => 7]);
});

it('proposes the approved arguments when the agent only simulates since', function (): void {
    $run = ($this->stopped)(($this->delete)());
    [$request] = ($this->pending)();
    $this->approvals->decide($request->id, true, 3, new DateTimeImmutable, '', 3, ['id' => 9]);
    $this->agents = new AgentRegistry;
    $this->agents->add((new AgentBuilder('writer'))->instructions('Write.')->uses('site/read', 'site/write', 'site/delete')->dryRun());
    $gateway = new class($this->doubles) implements Simulation, ToolGateway
    {
        /** @var list<array<string, mixed>> */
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
            $this->simulated[] = $call->arguments;

            return ToolResult::success($call, ['proposed' => true]);
        }
    };
    (new ExecuteRun(
        $this->agents, $this->doubles, $this->doubles, $this->doubles, $this->doubles, $this->doubles, $gateway, $this->doubles, $this->doubles, $this->doubles, $this->approvals,
        now: fn () => $this->clock,
    ))->execute($run->id);

    expect($this->doubles->runs[$run->id]->status)->toBe(RunStatus::Completed)
        ->and($this->doubles->executed)->toBe([])
        ->and($gateway->simulated)->toBe([['id' => 9]]);
});
