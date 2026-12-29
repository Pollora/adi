<?php

declare(strict_types=1);

use Pollora\Adi\AgentBuilder;
use Pollora\Adi\AgentRegistry;
use Pollora\Adi\Application\ApplyChangeset;
use Pollora\Adi\Domain\Agent\Trigger;
use Pollora\Adi\Domain\Change\Application;
use Pollora\Adi\Domain\Change\Change;
use Pollora\Adi\Domain\Change\ChangeStatus;
use Pollora\Adi\Domain\Change\RecordedChange;
use Pollora\Adi\Domain\Exception\AgentStoppedException;
use Pollora\Adi\Domain\Exception\ApprovalException;
use Pollora\Adi\Domain\Exception\ChangesetException;
use Pollora\Adi\Domain\Port\ChangesetApplication;
use Pollora\Adi\Domain\Run\IdempotencyKey;
use Pollora\Adi\Domain\Run\Retention;
use Pollora\Adi\Domain\Run\Run;
use Pollora\Adi\Domain\Run\RunEventType;
use Pollora\Adi\Domain\Run\RunStatus;
use Pollora\Adi\Domain\Tool\ToolCall;
use Pollora\Adi\Domain\Tool\ToolResult;
use Pollora\Adi\Tests\Fixtures\PendingChangesetsInMemory;
use Pollora\Adi\Tests\Fixtures\RunDoubles;

beforeEach(function (): void {
    $this->doubles = new RunDoubles;
    $this->store = new PendingChangesetsInMemory;
    $this->agents = new AgentRegistry;
    $this->agents->add((new AgentBuilder('writer'))->instructions('Write.')->uses('site/write', 'site/other'));

    $this->application = new class implements ChangesetApplication
    {
        /** @var list<string> */
        public array $applied = [];

        /** @var array<string, string> By ability. */
        public array $refused = [];

        /** @var array<string, string> By ability. */
        public array $failing = [];

        public ?Closure $after = null;

        public function refusal(ToolCall $call, Run $run, array $proposed): ?string
        {
            return $this->refused[$call->ability] ?? null;
        }

        public function apply(ToolCall $call, Run $run, array $proposed): ToolResult
        {
            if (isset($this->failing[$call->ability])) {
                return ToolResult::failure($call, $this->failing[$call->ability]);
            }

            $this->applied[] = $call->ability.'@'.$call->position.':'.$call->index.'='.count($proposed);
            ($this->after ?? static fn (): null => null)();

            return ToolResult::success($call, ['ok' => true]);
        }
    };

    $run = Run::queue('run-1', 'writer', Trigger::manual(), IdempotencyKey::for('writer', Trigger::manual()), new DateTimeImmutable, initiatedBy: 5, dryRun: true);
    $this->doubles->add($run);
    $this->finish = function (RunStatus $status = RunStatus::Completed): void {
        $running = $this->doubles->update($this->doubles->runs['run-1']->become(RunStatus::Running, new DateTimeImmutable));
        $this->doubles->update($running->become($status, new DateTimeImmutable));
    };

    /** Two calls, the first with two changes. */
    $this->propose = function (): void {
        $change = new Change('post', '7', ['a' => 1], ['a' => 2]);
        $first = new ToolCall('1', 'site/write', ['id' => 7], position: 1, index: 0);
        $this->store->propose('run-1', $first, 0, $change);
        $this->store->propose('run-1', $first, 1, $change);
        $this->store->propose('run-1', new ToolCall('2', 'site/other', [], position: 3, index: 0), 0, $change);
    };

    $this->apply = fn (int $user = 9, bool $fourEyes = false, ?Closure $now = null): Application => (new ApplyChangeset(
        $this->agents, $this->doubles, $this->doubles, $this->store, $this->application, $this->doubles, $this->doubles, new Retention, $now, $fourEyes,
    ))->apply('run-1', $user);

    $this->set = function (int $rank, ChangeStatus $status): void {
        $was = $this->store->changes[$rank];
        $this->store->changes[$rank] = new RecordedChange($was->id, $was->runId, $was->callId, $was->position, $was->index, $was->rank, $was->ability, $was->arguments, $was->change, $was->beforeFingerprint, $status, $was->createdAt);
    };
});

it('makes the calls proposed, in their order, and says who asked', function (): void {
    ($this->propose)();
    ($this->finish)();

    $application = ($this->apply)();

    expect($application->complete())->toBeTrue()
        ->and([$application->applied, $application->calls])->toBe([2, 2])
        ->and($this->application->applied)->toBe(['site/write@1:0=2', 'site/other@3:0=1'])
        ->and($this->doubles->journalled(RunEventType::ToolCalled))->toBe(['site/write', 'site/other'])
        ->and($this->doubles->events[0]->type)->toBe(RunEventType::ChangesetApplied)
        ->and($this->doubles->events[0]->details)->toBe(['by' => 9]);
});

it('makes nothing when one call would no longer do what was proposed', function (): void {
    ($this->propose)();
    ($this->finish)();
    $this->application->refused['site/other'] = 'Changed.';

    expect(fn () => ($this->apply)())->toThrow(ChangesetException::class, 'site/other')
        ->and($this->application->applied)->toBe([])
        ->and($this->doubles->events)->toBe([]);
});

it('stops at the first call that fails, and reports what was made', function (): void {
    ($this->propose)();
    ($this->finish)();
    $this->application->failing['site/write'] = 'No.';

    $application = ($this->apply)();

    expect([$application->applied, $application->calls, $application->error])->toBe([0, 2, 'No.'])
        ->and($this->application->applied)->toBe([]);
});

it('ends the calls left when the agent is stopped meanwhile', function (): void {
    ($this->propose)();
    ($this->finish)();
    $this->application->after = fn () => $this->doubles->stop('writer');

    $application = ($this->apply)();

    expect($application->applied)->toBe(1)->and($application->error)->toContain('stopped');
});

it('lets only a person with the right apply', function (Closure $arrange, int $user, bool $fourEyes, string $why): void {
    ($this->propose)();
    ($this->finish)();
    $arrange->call($this);

    expect(fn () => ($this->apply)($user, $fourEyes))->toThrow(ApprovalException::class, $why)
        ->and($this->application->applied)->toBe([]);
})->with([
    'an agent' => [function (): void {
        $this->doubles->agentUsers = [40];
    }, 40, false, 'by a person'],
    'no right' => [function (): void {
        $this->doubles->withoutRight = [9];
    }, 9, false, 'no right'],
    'four eyes' => [function (): void {}, 5, true, 'another person'],
]);

it('applies nothing of a run that did not complete, or that proposes nothing', function (Closure $arrange, string $why): void {
    $arrange->call($this);

    expect(fn () => ($this->apply)())->toThrow(ChangesetException::class, $why)
        ->and($this->application->applied)->toBe([]);
})->with([
    'still queued' => [function (): void {
        ($this->propose)();
    }, 'did not complete'],
    'failed' => [function (): void {
        ($this->propose)();
        ($this->finish)(RunStatus::Failed);
    }, 'did not complete'],
    'nothing' => [function (): void {
        ($this->finish)();
    }, 'nothing left'],
    'already applied' => [function (): void {
        ($this->propose)();
        ($this->finish)();
        foreach ([0, 1, 2] as $rank) {
            ($this->set)($rank, ChangeStatus::Applied);
        }
    }, 'nothing left'],
    'underway' => [function (): void {
        ($this->propose)();
        ($this->finish)();
        ($this->set)(0, ChangeStatus::Applying);
    }, 'being applied'],
    'an ability taken from the agent' => [function (): void {
        ($this->propose)();
        ($this->finish)();
        $this->agents = new AgentRegistry;
        $this->agents->add((new AgentBuilder('writer'))->instructions('Write.')->uses('site/write'));
    }, 'may not use'],
]);

it('applies nothing for a stopped agent', function (): void {
    ($this->propose)();
    ($this->finish)();
    $this->doubles->stop('writer');

    expect(fn () => ($this->apply)())->toThrow(AgentStoppedException::class);
});

it('applies nothing too old, whether or not it was purged', function (): void {
    ($this->propose)();
    ($this->finish)();

    expect(fn () => ($this->apply)(now: fn (): DateTimeImmutable => new DateTimeImmutable('+8 days')))->toThrow(ChangesetException::class, 'too old')
        ->and($this->application->applied)->toBe([]);
});
