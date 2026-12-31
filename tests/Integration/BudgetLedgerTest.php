<?php

declare(strict_types=1);

use Pollora\Adi\Domain\Agent\AgentBudget;
use Pollora\Adi\Domain\Agent\OnExceed;
use Pollora\Adi\Domain\Exception\BudgetExceededException;
use Pollora\Adi\Domain\Exception\BudgetLedgerException;
use Pollora\Adi\Domain\Money;
use Pollora\Adi\Infrastructure\WordPress\LedgerSchema;
use Pollora\Adi\Infrastructure\WordPress\WpdbBudgetLedger;

require_once __DIR__.'/run.php';

/**
 * Start the worker script in its own PHP process.
 *
 * @return array{resource, resource} The process and its output.
 */
function worker(string ...$arguments): array
{
    $process = proc_open([PHP_BINARY, __DIR__.'/worker.php', ...$arguments], [1 => ['pipe', 'w'], 2 => STDERR], $pipes);
    expect($process)->toBeResource();

    return [$process, $pipes[1]];
}

/** Spent and reserved together, on the month of an agent, in micros. */
function committed(string $agent): int
{
    global $wpdb;

    return (int) $wpdb->get_var($wpdb->prepare(
        'SELECT spent + reserved FROM %i WHERE envelope = %s',
        (new LedgerSchema($wpdb))->budgets(),
        "agent:{$agent}:".(new DateTimeImmutable('now', wp_timezone()))->format('Y-m'),
    ));
}

beforeEach(function (): void {
    global $wpdb;

    (new LedgerSchema($wpdb))->install();
    $this->ledger = new WpdbBudgetLedger($wpdb);
    $this->agent = 'it-'.bin2hex(random_bytes(6));
});

it('never lets concurrent processes take more than the envelope holds', function (): void {
    $signal = sys_get_temp_dir().'/adi-go-'.$this->agent;
    $workers = array_map(fn (): array => worker('race', $this->agent, $signal), range(1, 8));
    $taken = 0;

    // Released together once all are loaded: a slow start cannot weaken or break the race.
    foreach ($workers as [, $output]) {
        expect(fgets($output))->toBe("ready\n");
    }

    touch($signal);

    foreach ($workers as [$process, $output]) {
        $report = json_decode((string) stream_get_contents($output), true);
        proc_close($process);

        expect($report['errors'])->toBe([]);
        $taken += $report['taken'];
    }

    unlink($signal);

    // 1600 attempts for 1000 places.
    expect($taken)->toBe(1000)->and(committed($this->agent))->toBe(10_000_000);
});

it('throws, rather than dropping a cost, while another process holds the reservation', function (): void {
    global $wpdb;

    $reservation = $this->ledger->reserve(integrationRun($this->agent), new AgentBudget, Money::of(1));
    $flag = sys_get_temp_dir().'/adi-hold-'.$this->agent;
    [$process] = worker('hold', $reservation->id, $flag);

    for ($i = 0; $i < 100 && ! file_exists($flag); $i++) {
        usleep(100_000);
    }

    expect(file_exists($flag))->toBeTrue();
    $wpdb->query('SET SESSION innodb_lock_wait_timeout = 1');
    $shown = $wpdb->suppress_errors(true);

    try {
        expect(fn () => $this->ledger->debit($reservation, Money::of(0.5)))->toThrow(BudgetLedgerException::class, 'Lock wait timeout');
    } finally {
        $wpdb->suppress_errors($shown);
        $wpdb->query('SET SESSION innodb_lock_wait_timeout = 50');
        proc_close($process);
        unlink($flag);
    }

    // Once the lock is gone the cost is booked.
    $this->ledger->debit($reservation, Money::of(0.5));
    $this->ledger->release($reservation);

    expect(committed($this->agent))->toBe(500_000);
});

it('keeps a reservation for at least its lifetime, wherever in a second it was made', function (): void {
    global $wpdb;

    $brief = new WpdbBudgetLedger($wpdb, lifetime: 1);
    $budget = new AgentBudget(perMonth: Money::of(1));

    // Just before the next second: a date rounded down would expire at once.
    usleep((int) ((1.95 - fmod(microtime(true), 1.0)) * 1_000_000) % 1_000_000);
    $brief->reserve(integrationRun($this->agent), $budget, Money::of(1));
    usleep(200_000);

    expect(fn () => $brief->reserve(integrationRun($this->agent), $budget, Money::of(1)))->toThrow(BudgetExceededException::class);
});

it('gives back the reservation of a process that never settled it', function (): void {
    global $wpdb;

    $brief = new WpdbBudgetLedger($wpdb, lifetime: 1);
    $budget = new AgentBudget(perMonth: Money::of(1));
    $brief->reserve(integrationRun($this->agent), $budget, Money::of(1));

    expect(fn () => $brief->reserve(integrationRun($this->agent), $budget, Money::of(1)))->toThrow(BudgetExceededException::class);

    sleep(2);
    $brief->reserve(integrationRun($this->agent), $budget, Money::of(1));

    expect(committed($this->agent))->toBe(1_000_000);
});

it('says once that an envelope reached its alert threshold', function (): void {
    global $wpdb;

    $alerts = [];
    $listen = static function (string $scope, ?string $agent, Money $spent, Money $cap) use (&$alerts): void {
        $alerts[] = [$scope, $agent, $spent->micros, $cap->micros];
    };
    add_action(WpdbBudgetLedger::ALERT_HOOK, $listen, 10, 4);

    $agent = 'it-'.bin2hex(random_bytes(6));
    $ledger = new WpdbBudgetLedger($wpdb, alertPercent: 50);
    $spend = static function (int $micros) use ($ledger, $agent): void {
        $reservation = $ledger->reserve(integrationRun($agent), new AgentBudget(perRun: Money::micros(1000), perMonth: Money::micros(1000)), Money::micros($micros));
        $ledger->debit($reservation, Money::micros($micros));
    };

    $spend(499);
    expect($alerts)->toBe([]);

    $spend(100);
    $spend(100);
    remove_action(WpdbBudgetLedger::ALERT_HOOK, $listen, 10);

    expect($alerts)->toBe([['agent', $agent, 599, 1000]]);
});

it('goes past the caps of an agent set to warn, never past that of the site', function (): void {
    global $wpdb;

    $agent = 'it-'.bin2hex(random_bytes(6));
    $budget = new AgentBudget(perRun: Money::micros(100), perMonth: Money::micros(100), onExceed: OnExceed::Alert);
    $ledger = new WpdbBudgetLedger($wpdb);

    $ledger->debit($ledger->reserve(integrationRun($agent), $budget, Money::micros(500)), Money::micros(500));

    expect($ledger->agent($agent)->spent->micros)->toBe(500)
        ->and(fn () => (new WpdbBudgetLedger($wpdb, siteMonthly: Money::zero()))->reserve(integrationRun($agent), $budget, Money::micros(1)))
        ->toThrow(BudgetExceededException::class);
});
