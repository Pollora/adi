<?php

declare(strict_types=1);

use Pollora\Adi\AgentBuilder;
use Pollora\Adi\AgentRegistry;
use Pollora\Adi\Application\ExecuteRun;
use Pollora\Adi\Application\StartRun;
use Pollora\Adi\Domain\Agent\Trigger;
use Pollora\Adi\Domain\Run\RunStatus;
use Pollora\Adi\Tests\Fixtures\RunDoubles;

beforeEach(function (): void {
    $this->doubles = new RunDoubles;
    $this->clock = new DateTimeImmutable('2026-12-28 10:00:00 UTC');
    $this->agents = new AgentRegistry;
    $this->agents->add((new AgentBuilder('writer'))->instructions('Write.')->limits(maxConcurrentRuns: 2));

    $this->queue = fn (string $occurrence) => (new StartRun($this->agents, $this->doubles, $this->doubles, $this->doubles, fn () => $this->clock))
        ->start('writer', Trigger::manual(), occurrence: $occurrence);
    $this->execute = fn (string $id) => (new ExecuteRun(
        $this->agents, $this->doubles, $this->doubles, $this->doubles, $this->doubles, $this->doubles, $this->doubles, $this->doubles, $this->doubles, $this->doubles, $this->doubles->approvals,
        now: fn () => $this->clock,
    ))->execute($id);
});

it('keeps a run queued while its agent runs as many as it may', function (): void {
    $first = ($this->queue)('a');
    $second = ($this->queue)('b');
    $third = ($this->queue)('c');
    $this->doubles->runs[$first->id] = $first->become(RunStatus::Running, $this->clock);
    $this->doubles->runs[$second->id] = $second->become(RunStatus::Running, $this->clock);

    ($this->execute)($third->id);

    expect($this->doubles->runs[$third->id]->status)->toBe(RunStatus::Queued)
        ->and($this->doubles->events)->toBe([]);
});

it('takes the run once a place is free', function (): void {
    $first = ($this->queue)('a');
    $second = ($this->queue)('b');
    $third = ($this->queue)('c');
    $this->doubles->runs[$first->id] = $first->become(RunStatus::Running, $this->clock);
    $this->doubles->runs[$second->id] = $second->become(RunStatus::Running, $this->clock)->become(RunStatus::Completed, $this->clock);

    ($this->execute)($third->id);

    expect($this->doubles->runs[$third->id]->status)->not->toBe(RunStatus::Queued);
});

it('counts only the runs of the same agent', function (): void {
    $this->agents->add((new AgentBuilder('other'))->instructions('Other.')->limits(maxConcurrentRuns: 1));
    $busy = (new StartRun($this->agents, $this->doubles, $this->doubles, $this->doubles, fn () => $this->clock))->start('other', Trigger::manual());
    $this->doubles->runs[$busy->id] = $busy->become(RunStatus::Running, $this->clock);
    $mine = ($this->queue)('a');

    ($this->execute)($mine->id);

    expect($this->doubles->runs[$mine->id]->status)->not->toBe(RunStatus::Queued);
});

it('still takes a run whose agent is gone, so that the run can fail and say why', function (): void {
    $run = ($this->queue)('a');
    $this->agents = new AgentRegistry;

    ($this->execute)($run->id);

    expect($this->doubles->runs[$run->id]->status)->toBe(RunStatus::Failed);
});
