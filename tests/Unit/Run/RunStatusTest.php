<?php

declare(strict_types=1);

use Pollora\Adi\Domain\Run\RunStatus;

dataset('every pair of statuses', function (): iterable {
    $allowed = [
        'queued' => ['running', 'awaiting_approval', 'failed', 'cancelled', 'budget_exceeded'],
        'running' => ['awaiting_approval', 'completed', 'failed', 'cancelled', 'budget_exceeded', 'timed_out'],
        'awaiting_approval' => ['running', 'cancelled', 'timed_out'],
        'completed' => [],
        'failed' => [],
        'cancelled' => [],
        'budget_exceeded' => [],
        'timed_out' => [],
    ];

    foreach (RunStatus::cases() as $from) {
        foreach (RunStatus::cases() as $to) {
            yield "{$from->value} to {$to->value}" => [$from, $to, in_array($to->value, $allowed[$from->value], true)];
        }
    }
});

it('allows only the documented transitions', function (RunStatus $from, RunStatus $to, bool $allowed): void {
    expect($from->canBecome($to))->toBe($allowed);
})->with('every pair of statuses');

it('knows which statuses end a run', function (RunStatus $status, bool $final): void {
    expect($status->isFinal())->toBe($final);
})->with([
    [RunStatus::Queued, false],
    [RunStatus::Running, false],
    [RunStatus::AwaitingApproval, false],
    [RunStatus::Completed, true],
    [RunStatus::Failed, true],
    [RunStatus::Cancelled, true],
    [RunStatus::BudgetExceeded, true],
    [RunStatus::TimedOut, true],
]);
