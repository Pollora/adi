<?php

declare(strict_types=1);

use Brain\Monkey;
use Brain\Monkey\Functions;
use Pollora\Adi\Domain\Agent\AgentBudget;
use Pollora\Adi\Domain\Agent\Trigger;
use Pollora\Adi\Domain\Budget\Reservation;
use Pollora\Adi\Domain\Exception\BudgetExceededException;
use Pollora\Adi\Domain\Exception\BudgetLedgerException;
use Pollora\Adi\Domain\Money;
use Pollora\Adi\Domain\Run\IdempotencyKey;
use Pollora\Adi\Domain\Run\Run;
use Pollora\Adi\Infrastructure\WordPress\WpdbBudgetLedger;

require_once __DIR__.'/../../Fixtures/wpdb.php';

function budgetRun(string $id = 'r1'): Run
{
    return Run::queue($id, 'writer', Trigger::manual(), IdempotencyKey::for('writer', Trigger::manual()), new DateTimeImmutable);
}

function unit(float $amount): Money
{
    return Money::of($amount);
}

beforeEach(function (): void {
    Monkey\setUp();

    defined('ARRAY_A') || define('ARRAY_A', 'ARRAY_A');
    $ids = 0;
    Functions\when('wp_generate_uuid4')->alias(function () use (&$ids): string {
        return 'reservation-'.++$ids;
    });
    Functions\when('wp_json_encode')->alias(static fn (mixed $value): string|false => json_encode($value));

    $this->database = new wpdb;
    $this->clock = new DateTimeImmutable('2026-12-31 23:00:00', new DateTimeZone('UTC'));
    $this->ledger = new WpdbBudgetLedger($this->database, unit(100), 600, fn (): DateTimeImmutable => $this->clock);
    $this->budget = new AgentBudget(perRun: unit(1), perMonth: unit(3));
});

afterEach(function (): void {
    Monkey\tearDown();
});

/**
 * Spent and reserved of an envelope, in units.
 *
 * @return array{int|float, int|float}
 */
function envelope(wpdb $database, string $name): array
{
    return [$database->envelopes[$name]['spent'] / 1_000_000, $database->envelopes[$name]['reserved'] / 1_000_000];
}

it('sets an amount aside on the run, the agent month and the site month', function (): void {
    $this->ledger->reserve(budgetRun(), $this->budget, unit(0.5));

    foreach (['run:r1', 'agent:writer:2026-12', 'site:2026-12'] as $name) {
        expect(envelope($this->database, $name))->toBe([0, 0.5]);
    }
});

it('takes from no envelope when one of them is too small, and says what is left', function (): void {
    $this->ledger->reserve(budgetRun(), $this->budget, unit(0.75));

    expect(fn () => $this->ledger->reserve(budgetRun(), $this->budget, unit(0.5)))
        ->toThrow(BudgetExceededException::class, 'needs 500000 micros and 250000 are left')
        ->and(envelope($this->database, 'site:2026-12'))->toBe([0, 0.75])
        ->and($this->database->reservations)->toHaveCount(1);
});

it('records an envelope without a cap, and reserves nothing on a full one even for nothing more', function (): void {
    $this->ledger->reserve(budgetRun(), new AgentBudget, unit(50));

    expect(envelope($this->database, 'run:r1'))->toBe([0, 50])
        ->and(fn () => $this->ledger->reserve(budgetRun('r2'), new AgentBudget, unit(51)))->toThrow(BudgetExceededException::class);
});

it('turns a reservation into what was spent, once, and gives the rest back once', function (): void {
    $reservation = $this->ledger->reserve(budgetRun(), $this->budget, unit(1));

    $this->ledger->debit($reservation, unit(0.25));
    $this->ledger->debit($reservation, unit(0.25));

    expect(envelope($this->database, 'run:r1'))->toBe([0.25, 0.75]);

    $this->ledger->release($reservation);
    $this->ledger->release($reservation);

    expect(envelope($this->database, 'run:r1'))->toBe([0.25, 0]);
});

it('counts all of a cost above its reservation', function (): void {
    $first = $this->ledger->reserve(budgetRun('r1'), $this->budget, unit(0.5));
    $this->ledger->reserve(budgetRun('r2'), $this->budget, unit(0.5));

    $this->ledger->debit($first, unit(2));
    $this->ledger->release($first);

    // The other reservation is untouched.
    expect(envelope($this->database, 'agent:writer:2026-12'))->toBe([2, 0.5]);
});

it('gives back what nobody settled when the room is needed, and still counts a late bill', function (): void {
    $lost = $this->ledger->reserve(budgetRun(), $this->budget, unit(1));
    $this->clock = $this->clock->modify('+10 minutes');

    $this->ledger->reserve(budgetRun(), $this->budget, unit(1));
    $this->ledger->debit($lost, unit(0.25));
    $this->ledger->release($lost);

    expect(envelope($this->database, 'run:r1'))->toBe([0.25, 1])
        // Booked in the month it was reserved, though the clock has moved to the next.
        ->and(envelope($this->database, 'agent:writer:2026-12'))->toBe([0.25, 1]);
});

it('refuses to book a cost on a reservation it does not hold, and releases it quietly', function (): void {
    $gone = new Reservation('gone', 'r1', unit(1));
    $this->ledger->release($gone);

    expect(fn () => $this->ledger->debit($gone, unit(1)))->toThrow(BudgetLedgerException::class, 'holds no reservation "gone"');
});

it('does not take a failed read for a missing reservation', function (): void {
    $reservation = $this->ledger->reserve(budgetRun(), $this->budget, unit(1));
    $this->database->readFailures = ['Server has gone away'];

    expect(fn () => $this->ledger->debit($reservation, unit(0.5)))->toThrow(BudgetLedgerException::class, 'could not be read: Server has gone away')
        ->and(envelope($this->database, 'run:r1'))->toBe([0, 1]);
});

it('reads again after a lock wait timeout', function (): void {
    $reservation = $this->ledger->reserve(budgetRun(), $this->budget, unit(1));
    $this->database->readFailures = ['Lock wait timeout exceeded; try restarting transaction'];
    $this->ledger->debit($reservation, unit(0.5));

    expect(envelope($this->database, 'run:r1'))->toBe([0.5, 0.5]);
});

it('gives back every expired reservation, however many', function (): void {
    foreach (range(1, 101) as $ignored) {
        $this->ledger->reserve(budgetRun(), new AgentBudget, unit(0.01));
    }

    $this->clock = $this->clock->modify('+10 minutes');

    expect($this->ledger->releaseExpired())->toBe(101)
        ->and(envelope($this->database, 'run:r1'))->toBe([0, 0]);
});

it('starts again after a deadlock, and gives up on any other failure', function (): void {
    $this->database->failures = ['Deadlock found when trying to get lock'];
    $this->ledger->reserve(budgetRun(), $this->budget, unit(0.5));

    expect(envelope($this->database, 'run:r1'))->toBe([0, 0.5]);

    $this->database->failures = ['Disk full'];

    expect(fn () => $this->ledger->reserve(budgetRun(), $this->budget, unit(0.25)))->toThrow(BudgetLedgerException::class, 'Disk full')
        ->and(envelope($this->database, 'run:r1'))->toBe([0, 0.5]);
});
