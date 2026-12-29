<?php

declare(strict_types=1);

use Pollora\Adi\AgentBuilder;
use Pollora\Adi\AgentRegistry;
use Pollora\Adi\Application\SettleRun;
use Pollora\Adi\Application\StartRun;
use Pollora\Adi\Application\SweepRuns;
use Pollora\Adi\Domain\Agent\Trigger;
use Pollora\Adi\Domain\Exception\DispatchException;
use Pollora\Adi\Domain\Exception\InvalidRunTransitionException;
use Pollora\Adi\Domain\Port\RunJournal;
use Pollora\Adi\Domain\Run\Run;
use Pollora\Adi\Domain\Run\RunEvent;
use Pollora\Adi\Domain\Run\RunEventType;
use Pollora\Adi\Domain\Run\RunStatus;
use Pollora\Adi\Tests\Fixtures\RunDoubles;

beforeEach(function (): void {
    $this->doubles = new RunDoubles;
    $this->clock = new DateTimeImmutable('2026-12-28 10:00:00 UTC');
    $this->agents = new AgentRegistry;
    $this->agents->add((new AgentBuilder('writer'))->instructions('Write.')->limits(maxSeconds: 900));

    $this->queued = fn (string $occurrence = ''): Run => (new StartRun($this->agents, $this->doubles, $this->doubles, $this->doubles, fn () => $this->clock))
        ->start('writer', Trigger::manual(), occurrence: $occurrence);
    $this->running = fn (string $occurrence = ''): Run => $this->doubles->update(($this->queued)($occurrence)->become(RunStatus::Running, $this->clock));
    $this->tool = fn (Run $run, RunEventType $type, int $index, string $ability) => $this->doubles->record(
        new RunEvent($run->id, $type, $this->clock, ['position' => 1, 'index' => $index, 'ability' => $ability]),
    );
    $this->sweep = function (int $secondsLater): void {
        $later = $this->clock->modify("+{$secondsLater} seconds");
        // The doubles read conversations with of(): the journal is read here.
        $journal = new class($this->doubles) implements RunJournal
        {
            public function __construct(private readonly RunDoubles $doubles) {}

            public function record(RunEvent $event): void
            {
                $this->doubles->record($event);
            }

            public function of(string $runId): array
            {
                return array_values(array_filter($this->doubles->events, static fn (RunEvent $event): bool => $event->runId === $runId));
            }
        };

        $settlement = new SettleRun($this->doubles, $journal, $this->doubles->approvals, $this->doubles, fn () => $later);
        (new SweepRuns($this->agents, $this->doubles, $journal, $this->doubles, $settlement, fn () => $later))->sweep();
    };
});

it('keeps a run it could not send, so that the sweep sends it again', function (): void {
    $this->doubles->dispatchFails = DispatchException::refused('x', 'no scheduler');
    $run = ($this->queued)();
    $this->doubles->dispatchFails = null;

    ($this->sweep)(299);
    expect($this->doubles->dispatched)->toBe([]);

    ($this->sweep)(300);
    expect($this->doubles->dispatched)->toBe([$run->id])
        ->and($this->doubles->runs[$run->id]->status)->toBe(RunStatus::Queued);
});

it('fails a run silent for longer than it may last, and only then', function (): void {
    $run = ($this->running)();

    ($this->sweep)(1199);
    expect($this->doubles->runs[$run->id]->status)->toBe(RunStatus::Running);

    ($this->sweep)(1200);
    expect($this->doubles->runs[$run->id]->status)->toBe(RunStatus::Failed)
        ->and($this->doubles->runs[$run->id]->reason)->not->toContain('unknown')
        ->and($this->doubles->journalled(RunEventType::StatusChanged))->toBe(['failed'])
        ->and($this->doubles->dispatched)->toBe([$run->id]);
});

it('names the calls whose outcome nobody knows', function (): void {
    $run = ($this->running)();
    ($this->tool)($run, RunEventType::ToolStarted, 0, 'site/read');
    ($this->tool)($run, RunEventType::ToolCalled, 0, 'site/read');
    ($this->tool)($run, RunEventType::ToolStarted, 1, 'site/write');

    ($this->sweep)(1200);

    expect($this->doubles->runs[$run->id]->reason)->toContain('unknown: site/write.')->not->toContain('site/read');
});

it('closes the runs of an agent removed since on the default limits', function (): void {
    $run = ($this->running)();
    $this->agents = new AgentRegistry;

    ($this->sweep)(600);

    expect($this->doubles->runs[$run->id]->status)->toBe(RunStatus::Failed);
});

it('closes the runs of an agent whose definition no longer builds', function (): void {
    $run = ($this->running)();
    $this->agents = new AgentRegistry;
    $this->agents->add(new AgentBuilder('writer'));

    ($this->sweep)(600);

    expect($this->doubles->runs[$run->id]->status)->toBe(RunStatus::Failed);
});

it('leaves a run waiting for approval alone', function (): void {
    $run = $this->doubles->update(($this->running)()->become(RunStatus::AwaitingApproval, $this->clock));

    ($this->sweep)(100_000);

    expect($this->doubles->runs[$run->id])->toBe($run);
});

it('sees to the other runs when one fails, then reports it', function (): void {
    ($this->queued)('one');
    $second = ($this->running)('two');
    $this->doubles->dispatchFails = DispatchException::refused('x', 'no scheduler');

    expect(fn () => ($this->sweep)(1200))->toThrow(DispatchException::class)
        ->and($this->doubles->runs[$second->id]->status)->toBe(RunStatus::Failed);
});

it('reaches the lost run of another agent behind a backlog that finds no room', function (): void {
    $this->agents->add((new AgentBuilder('other'))->instructions('Other.'));
    ($this->running)('busy');

    for ($i = 0; $i < 100; $i++) {
        ($this->queued)("waiting-{$i}");
    }

    $this->clock = $this->clock->modify('+1 second');
    $other = (new StartRun($this->agents, $this->doubles, $this->doubles, $this->doubles, fn () => $this->clock))->start('other', Trigger::manual());
    $this->doubles->dispatched = [];

    // The full agent takes the whole batch of the first pass.
    ($this->sweep)(300);
    expect($this->doubles->dispatched)->toHaveCount(100)->not->toContain($other->id);

    ($this->sweep)(600);
    expect($this->doubles->dispatched)->toContain($other->id);
});

it('does not send a queued run another process changed in the meantime', function (): void {
    $run = ($this->queued)();
    $this->doubles->dispatched = [];
    $this->doubles->updateRefused = true;

    ($this->sweep)(300);

    expect($this->doubles->dispatched)->toBe([]);
});

it('sends again a queued run only', function (): void {
    $run = ($this->running)();

    expect(fn () => $run->resent($this->clock))->toThrow(InvalidRunTransitionException::class);
});
