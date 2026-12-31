<?php

declare(strict_types=1);

use Pollora\Adi\AgentBuilder;
use Pollora\Adi\AgentRegistry;
use Pollora\Adi\Application\ExecuteRun;
use Pollora\Adi\Application\StartRun;
use Pollora\Adi\Domain\Agent\Trigger;
use Pollora\Adi\Domain\Port\CallRate;
use Pollora\Adi\Domain\Run\RunStatus;
use Pollora\Adi\Tests\Fixtures\RunDoubles;

it('waits for room before calling a model, and gives up past the time of the run', function (int $seconds, RunStatus $status, array $waited): void {
    $doubles = new RunDoubles;
    $doubles->answers = [RunDoubles::says()];
    $agents = new AgentRegistry;
    $agents->add((new AgentBuilder('writer'))->instructions('Write.')->limits(maxSeconds: 60));
    $clock = new DateTimeImmutable('2026-12-28 10:00:00 UTC');
    $rate = new class($seconds) implements CallRate
    {
        private bool $asked = false;

        public function __construct(private readonly int $seconds) {}

        public function take(string $agentId): int
        {
            [$first, $this->asked] = [! $this->asked, true];

            return $first ? $this->seconds : 0;
        }
    };
    $waits = [];

    $run = (new StartRun($agents, $doubles, $doubles, $doubles, fn () => $clock))->start('writer', Trigger::manual());
    (new ExecuteRun(
        $agents, $doubles, $doubles, $doubles, $doubles, $doubles, $doubles, $doubles, $doubles, $doubles, $doubles->approvals,
        now: fn () => $clock,
        wait: function (int $wait) use (&$waits): void {
            $waits[] = $wait;
        },
        rate: $rate,
    ))->execute($run->id);

    expect($doubles->runs[$run->id]->status)->toBe($status)->and($waits)->toBe($waited);
})->with([
    'room in the next minute' => [20, RunStatus::Completed, [20]],
    'room too late' => [60, RunStatus::TimedOut, []],
]);
