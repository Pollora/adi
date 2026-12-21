<?php

declare(strict_types=1);

use Pollora\Adi\Domain\Agent\Trigger;
use Pollora\Adi\Domain\Exception\InvalidRunTransitionException;
use Pollora\Adi\Domain\Money;
use Pollora\Adi\Domain\Run\IdempotencyKey;
use Pollora\Adi\Domain\Run\Run;
use Pollora\Adi\Domain\Run\RunStatus;

function queuedRun(): Run
{
    $trigger = Trigger::manual();

    return Run::queue(
        'run-1',
        'seo-writer',
        $trigger,
        IdempotencyKey::for('seo-writer', $trigger, 'post:42'),
        new DateTimeImmutable('2026-12-21 10:00:00'),
        ['post' => 42],
        initiatedBy: 7,
    );
}

it('starts queued, without cost or steps', function (): void {
    $run = queuedRun();

    expect([$run->status, $run->cost->micros, $run->steps])->toBe([RunStatus::Queued, 0, 0]);
});

it('changes status and says when and why', function (): void {
    $at = new DateTimeImmutable('2026-12-21 10:05:00');
    $run = queuedRun()->become(RunStatus::Cancelled, $at, 'Kill switch');

    expect([$run->status, $run->changedAt, $run->reason])->toBe([RunStatus::Cancelled, $at, 'Kill switch']);
});

it('leaves the original run untouched when it changes', function (): void {
    $run = queuedRun();
    $run->become(RunStatus::Running, new DateTimeImmutable);

    expect($run->status)->toBe(RunStatus::Queued);
});

it('refuses a transition that is not allowed', function (): void {
    expect(fn (): Run => queuedRun()->become(RunStatus::Completed, new DateTimeImmutable))
        ->toThrow(InvalidRunTransitionException::class, 'cannot go from "queued" to "completed"');
});

it('adds up the cost and the steps of its model calls', function (): void {
    $run = queuedRun()
        ->become(RunStatus::Running, new DateTimeImmutable)
        ->step(Money::micros(300), new DateTimeImmutable)
        ->step(Money::micros(200), new DateTimeImmutable);

    expect([$run->cost->micros, $run->steps])->toBe([500, 2]);
});

it('keeps its cost and steps when it changes status', function (): void {
    $run = queuedRun()
        ->become(RunStatus::Running, new DateTimeImmutable)
        ->step(Money::micros(300), new DateTimeImmutable)
        ->become(RunStatus::AwaitingApproval, new DateTimeImmutable);

    expect([$run->cost->micros, $run->steps])->toBe([300, 1]);
});

it('refuses a step while it is not running', function (): void {
    expect(fn (): Run => queuedRun()->step(Money::zero(), new DateTimeImmutable))
        ->toThrow(InvalidRunTransitionException::class, 'cannot take a step');
});

it('is the same run once restored from storage', function (): void {
    $run = queuedRun()->become(RunStatus::Running, new DateTimeImmutable('2026-12-21 10:01:00'), 'Started');

    $restored = Run::restore(
        $run->id,
        $run->agentId,
        $run->trigger,
        IdempotencyKey::fromString($run->key->value),
        $run->inputs,
        $run->initiatedBy,
        $run->status,
        $run->cost,
        $run->steps,
        $run->queuedAt,
        $run->changedAt,
        $run->reason,
    );

    expect($restored)->toEqual($run);
});
