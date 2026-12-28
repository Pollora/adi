<?php

declare(strict_types=1);

/*
 * A second PHP process on the same database, for what one connection cannot show.
 *
 *     php worker.php race <agent> <signal>      reserves 0.01 two hundred times against a monthly cap of 10
 *     php worker.php hold <reservation> <file> locks a reservation, says so by creating the file, waits
 *     php worker.php add <agent> <signal>      stores a run of the same work as the others
 *     php worker.php claim <run> <signal>      takes a queued run
 *     php worker.php take <run> <signal>       takes a queued run of an agent limited to two at once
 */

use Pollora\Adi\Domain\Agent\AgentBudget;
use Pollora\Adi\Domain\Exception\BudgetExceededException;
use Pollora\Adi\Domain\Money;
use Pollora\Adi\Domain\Run\RunStatus;
use Pollora\Adi\Infrastructure\WordPress\LedgerSchema;
use Pollora\Adi\Infrastructure\WordPress\WpdbBudgetLedger;
use Pollora\Adi\Infrastructure\WordPress\WpdbRunStore;

require __DIR__.'/bootstrap.php';
require __DIR__.'/run.php';

/**
 * Say so, then wait for the others: how long WordPress takes to load then has no say in a race.
 */
function awaitSignal(string $signal): void
{
    echo "ready\n";

    for ($i = 0; $i < 60_000 && ! file_exists($signal); $i++) {
        usleep(1000);
    }
}

global $wpdb;

[, $mode, $subject, $argument] = $argv;
$ledger = new WpdbBudgetLedger($wpdb);

if ($mode === 'hold') {
    $wpdb->query('START TRANSACTION');
    $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE id = %s FOR UPDATE', (new LedgerSchema($wpdb))->ledger(), $subject));
    touch($argument);
    sleep(8);
    $wpdb->query('ROLLBACK');
    exit(0);
}

if ($mode === 'add' || $mode === 'claim' || $mode === 'take') {
    $runs = new WpdbRunStore($wpdb);
    $won = false;
    $errors = [];

    try {
        // Read before the start, so that every process holds the same state when it writes.
        $run = $mode === 'add' ? integrationRun($subject) : $runs->find($subject);
        awaitSignal($argument);
        $won = match ($mode) {
            'claim' => $runs->update($run->become(RunStatus::Running, new DateTimeImmutable)) !== null,
            'take' => $runs->take($run->become(RunStatus::Running, new DateTimeImmutable), 2) !== null,
            default => $runs->add($run),
        };
    } catch (Throwable $error) {
        $errors[] = $error->getMessage();
    }

    echo json_encode(['won' => $won, 'errors' => $errors]);
    exit(0);
}

$taken = 0;
$errors = [];

// Every process starts at the same instant.
awaitSignal($argument);

for ($i = 0; $i < 200; $i++) {
    try {
        $reservation = $ledger->reserve(integrationRun($subject), new AgentBudget(perMonth: Money::of(10)), Money::of(0.01));
        $taken++;

        if ($i % 2 === 0) {
            $ledger->debit($reservation, Money::of(0.01));
            $ledger->release($reservation);
        }
    } catch (BudgetExceededException) {
        // Expected once the envelope is full.
    } catch (Throwable $error) {
        $errors[] = $error->getMessage();
    }
}

echo json_encode(['taken' => $taken, 'errors' => $errors]);
