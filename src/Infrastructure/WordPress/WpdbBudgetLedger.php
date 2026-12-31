<?php

declare(strict_types=1);

namespace Pollora\Adi\Infrastructure\WordPress;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Pollora\Adi\Application\EffectiveBudgets;
use Pollora\Adi\Domain\Agent\AgentBudget;
use Pollora\Adi\Domain\Agent\OnExceed;
use Pollora\Adi\Domain\Budget\Reservation;
use Pollora\Adi\Domain\Budget\Spending;
use Pollora\Adi\Domain\Exception\BudgetExceededException;
use Pollora\Adi\Domain\Exception\BudgetLedgerException;
use Pollora\Adi\Domain\Money;
use Pollora\Adi\Domain\Port\BudgetLedger;
use Pollora\Adi\Domain\Port\BudgetReader;
use Pollora\Adi\Domain\Port\DelegatedBudgetReader;
use Pollora\Adi\Domain\Run\Run;
use Throwable;
use wpdb;

/**
 * The budget ledger in the database of the site.
 *
 * A run draws from up to three envelopes: itself, its agent for the month, and
 * the site for the month. An amount is set aside on all of them or on none,
 * each by a single conditional update, so two runs cannot both take the last
 * of an envelope. A reservation never settled, because the process died, is
 * given back once it expires.
 *
 * Do not call it inside a transaction of your own: MySQL would commit it.
 *
 * The first debit of a month that takes an envelope to the alert threshold of its
 * cap fires `adi/budget/alert`, once, with the scope (`site`, `agent` or
 * `delegated`), the agent id or null, what is spent and the cap, both Money.
 */
final class WpdbBudgetLedger implements BudgetLedger, BudgetReader, DelegatedBudgetReader
{
    public const string ALERT_HOOK = 'adi/budget/alert';

    /** A transaction chosen as the victim of a deadlock is run again. */
    private const int ATTEMPTS = 3;

    /** Expired reservations read at a time. */
    private const int BATCH = 100;

    /** What MySQL and MariaDB say when a transaction is worth running again. */
    private const string TRANSIENT = '/Deadlock|Lock wait timeout/';

    /** @var Closure(): DateTimeImmutable */
    private readonly Closure $now;

    private readonly LedgerSchema $schema;

    /**
     * @param  Money|null  $siteMonthly  What all agents together may spend in a month; no cap when null.
     * @param  int  $lifetime  Seconds after which an unsettled reservation is given back. Longer than any model call.
     * @param  (Closure(): DateTimeImmutable)|null  $now  The clock, in the timezone months are counted in; the site's by default.
     * @param  Money|null  $delegatedMonthly  What the runs asked by outside assistants may spend in a month.
     * @param  int  $alertPercent  The share of a cap, from 1 to 100, from which the alert is fired.
     */
    public function __construct(
        private readonly wpdb $database,
        private readonly ?Money $siteMonthly = null,
        private readonly int $lifetime = 3600,
        ?Closure $now = null,
        private readonly ?Money $delegatedMonthly = null,
        private readonly int $alertPercent = EffectiveBudgets::ALERT_PERCENT,
    ) {
        $this->now = $now ?? static fn (): DateTimeImmutable => new DateTimeImmutable('now', wp_timezone());
        $this->schema = new LedgerSchema($database);
    }

    /**
     * {@inheritDoc}
     *
     * @throws BudgetLedgerException
     */
    public function reserve(Run $run, AgentBudget $budget, Money $amount): Reservation
    {
        $caps = [
            $this->agentEnvelope($run->agentId) => $budget->perMonth,
            "run:{$run->id}" => $budget->perRun,
            $this->siteEnvelope() => $this->siteMonthly,
        ];

        if ($run->delegated) {
            $caps[$this->delegatedEnvelope()] = $this->delegatedMonthly;
        }

        // An agent set to warn goes past its own caps; those of the site still stop it. With no
        // monthly cap there is nothing to warn about: the cap of a run then stops it.
        $warnOnly = $budget->onExceed === OnExceed::Alert && $budget->perMonth instanceof Money ? [$this->agentEnvelope($run->agentId), "run:{$run->id}"] : [];

        // Outside the transaction: inside it, two runs creating the same row would deadlock.
        foreach (array_keys($caps) as $envelope) {
            $this->write('INSERT IGNORE INTO %i (envelope) VALUES (%s)', $this->schema->budgets(), $envelope);
        }

        $reservation = new Reservation(wp_generate_uuid4(), $run->id, $amount);
        $left = $this->setAside($reservation, $caps, $warnOnly);

        if ($left instanceof Money) {
            // What is missing may be held by reservations nobody will ever settle.
            $this->releaseExpired();
            $left = $this->setAside($reservation, $caps, $warnOnly);
        }

        if ($left instanceof Money) {
            throw BudgetExceededException::for($run->id, $amount, $left);
        }

        return $reservation;
    }

    /**
     * {@inheritDoc}
     *
     * @throws BudgetLedgerException
     */
    public function site(): Spending
    {
        return $this->spending($this->siteEnvelope());
    }

    /**
     * {@inheritDoc}
     *
     * @throws BudgetLedgerException
     */
    public function agent(string $agentId): Spending
    {
        return $this->spending($this->agentEnvelope($agentId));
    }

    /**
     * {@inheritDoc}
     *
     * @throws BudgetLedgerException
     */
    public function delegated(): Spending
    {
        return $this->spending($this->delegatedEnvelope());
    }

    public function delegatedCap(): ?Money
    {
        return $this->delegatedMonthly;
    }

    public function siteCap(): ?Money
    {
        return $this->siteMonthly;
    }

    /**
     * {@inheritDoc}
     *
     * A reservation is for one call: it is debited once, and a second debit changes nothing.
     * A reservation the ledger does not hold is an error: the money was spent and cannot be booked.
     *
     * @throws BudgetLedgerException
     */
    public function debit(Reservation $reservation, Money $cost): void
    {
        $debited = $this->transaction(function () use ($reservation, $cost): array {
            $row = $this->locked($reservation->id);

            if ($row === null) {
                throw BudgetLedgerException::unknownReservation($reservation->id);
            }

            if ($row['debited'] !== null) {
                return [];
            }

            // Already given back when the call outlived the reservation: the money is spent all the same.
            $held = (int) $row['released'] === 1 ? 0 : min($cost->micros, (int) $row['amount']);

            foreach ($this->envelopes($row) as $envelope) {
                $this->write(
                    'UPDATE %i SET spent = spent + %d, reserved = reserved - LEAST(reserved, %d), revision = revision + 1 WHERE envelope = %s',
                    $this->schema->budgets(),
                    $cost->micros,
                    $held,
                    $envelope,
                );
            }

            $this->write('UPDATE %i SET debited = %d WHERE id = %s', $this->schema->ledger(), $cost->micros, $reservation->id);

            return $this->envelopes($row);
        });

        // After the commit: an alert must neither hold the locks nor undo a debit.
        foreach ($debited as $envelope) {
            $this->alert($envelope);
        }
    }

    /**
     * {@inheritDoc}
     *
     * @throws BudgetLedgerException
     */
    public function release(Reservation $reservation): void
    {
        $this->giveBack($reservation->id);
    }

    /**
     * Give back the reservations older than their lifetime.
     *
     * Dates are stored to the second, rounded down: a reservation is given back once its
     * second of expiry has passed, so that it never lasts less than its lifetime.
     *
     * @return int How many were given back.
     *
     * @throws BudgetLedgerException
     */
    public function releaseExpired(): int
    {
        $released = 0;

        do {
            $ids = $this->database->get_col($this->database->prepare(
                'SELECT id FROM %i WHERE released = 0 AND expires_at < %s LIMIT %d',
                $this->schema->ledger(),
                $this->utc(),
                self::BATCH,
            ));
            $this->checkRead();

            foreach ($ids as $id) {
                $this->giveBack((string) $id);
            }

            $released += count($ids);
        } while (count($ids) === self::BATCH);

        return $released;
    }

    /**
     * Fire the alert of an envelope that has just reached its threshold.
     */
    private function alert(string $envelope): void
    {
        $parts = explode(':', $envelope);

        if ($parts[0] === 'run') {
            return;
        }

        try {
            // One update: of two debits reaching it together, one only says so.
            $reached = $this->write(
                'UPDATE %i SET alerted = 1 WHERE envelope = %s AND alerted = 0 AND cap > 0 AND spent * 100 >= cap * %d',
                $this->schema->budgets(),
                $envelope,
                $this->alertPercent,
            );

            if ($reached !== 1) {
                return;
            }

            $row = $this->database->get_row($this->database->prepare('SELECT spent, cap FROM %i WHERE envelope = %s', $this->schema->budgets(), $envelope), ARRAY_A);
            $this->checkRead();

            do_action(self::ALERT_HOOK, $parts[0], $parts[0] === 'agent' ? $parts[1] : null, Money::micros((int) ($row['spent'] ?? 0)), Money::micros((int) ($row['cap'] ?? 0)));
        } catch (Throwable $error) {
            // The money is booked: a warning that fails must not fail the call.
            error_log(sprintf('adi: the alert of a budget failed (%s)', $error::class));
        }
    }

    private function spending(string $envelope): Spending
    {
        $row = $this->database->get_row($this->database->prepare('SELECT spent, reserved FROM %i WHERE envelope = %s', $this->schema->budgets(), $envelope), ARRAY_A);
        $this->checkRead();

        return new Spending(Money::micros((int) ($row['spent'] ?? 0)), Money::micros((int) ($row['reserved'] ?? 0)));
    }

    private function agentEnvelope(string $agentId): string
    {
        return "agent:{$agentId}:".($this->now)()->format('Y-m');
    }

    private function delegatedEnvelope(): string
    {
        return 'delegated:'.($this->now)()->format('Y-m');
    }

    private function siteEnvelope(): string
    {
        return 'site:'.($this->now)()->format('Y-m');
    }

    /**
     * Release what a reservation still holds. Releasing twice has no effect.
     *
     * @throws BudgetLedgerException
     */
    private function giveBack(string $id): void
    {
        $this->transaction(function () use ($id): void {
            $row = $this->locked($id);

            if ($row === null || (int) $row['released'] === 1) {
                return;
            }

            $rest = max(0, (int) $row['amount'] - (int) $row['debited']);

            foreach ($this->envelopes($row) as $envelope) {
                $this->write(
                    'UPDATE %i SET reserved = reserved - LEAST(reserved, %d), revision = revision + 1 WHERE envelope = %s',
                    $this->schema->budgets(),
                    $rest,
                    $envelope,
                );
            }

            $this->write('UPDATE %i SET released = 1 WHERE id = %s', $this->schema->ledger(), $id);
        });
    }

    /**
     * Take the amount from every envelope, or from none.
     *
     * @param  array<string, Money|null>  $caps  Cap of each envelope, in the order they are locked.
     * @param  list<string>  $warnOnly  Envelopes whose cap is kept for the alert and refuses nothing.
     * @return Money|null What is left in the envelope that refused, or null once reserved.
     *
     * @throws BudgetLedgerException
     */
    private function setAside(Reservation $reservation, array $caps, array $warnOnly): ?Money
    {
        ksort($caps);

        return $this->transaction(function () use ($reservation, $caps, $warnOnly): ?Money {
            $micros = $reservation->amount->micros;

            foreach ($caps as $envelope => $cap) {
                $cap = in_array($envelope, $warnOnly, true) ? null : $cap;

                // The revision makes the row change even for an amount of zero, so that no row changed means no room.
                $taken = $cap instanceof Money
                    ? $this->write(
                        'UPDATE %i SET reserved = reserved + %d, revision = revision + 1 WHERE envelope = %s AND spent + reserved + %d <= %d',
                        $this->schema->budgets(),
                        $micros,
                        $envelope,
                        $micros,
                        $cap->micros,
                    )
                    : $this->write('UPDATE %i SET reserved = reserved + %d, revision = revision + 1 WHERE envelope = %s', $this->schema->budgets(), $micros, $envelope);

                if ($taken === 0 && $cap instanceof Money) {
                    $used = (int) $this->database->get_var($this->database->prepare('SELECT spent + reserved FROM %i WHERE envelope = %s', $this->schema->budgets(), $envelope));
                    $this->checkRead();

                    return Money::micros(max(0, $cap->micros - $used));
                }
            }

            // The cap this reservation was held to, which its debit is compared with.
            foreach ($caps as $envelope => $cap) {
                $cap instanceof Money
                    ? $this->write('UPDATE %i SET cap = %d WHERE envelope = %s', $this->schema->budgets(), $cap->micros, $envelope)
                    : $this->write('UPDATE %i SET cap = NULL WHERE envelope = %s', $this->schema->budgets(), $envelope);
            }

            $this->write(
                'INSERT INTO %i (id, run_id, envelopes, amount, expires_at) VALUES (%s, %s, %s, %d, %s)',
                $this->schema->ledger(),
                $reservation->id,
                $reservation->runId,
                (string) wp_json_encode(array_keys($caps)),
                $micros,
                $this->utc($this->lifetime),
            );

            return null;
        }, keep: static fn (?Money $left): bool => ! $left instanceof Money);
    }

    /**
     * Run statements together. They are rolled back on failure, or when `keep` says so.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @param  (Closure(T): bool)|null  $keep
     * @return T
     *
     * @throws BudgetLedgerException
     */
    private function transaction(Closure $work, ?Closure $keep = null): mixed
    {
        for ($attempt = 1; ; $attempt++) {
            $this->write('START TRANSACTION');

            try {
                $result = $work();
                $this->write(! $keep instanceof Closure || $keep($result) ? 'COMMIT' : 'ROLLBACK');

                return $result;
            } catch (Throwable $exception) {
                $this->database->query('ROLLBACK');

                if ($attempt === self::ATTEMPTS || ! $this->isTransient($exception)) {
                    throw $exception;
                }
            }
        }
    }

    /**
     * Whether the database refused for a reason that passes.
     */
    private function isTransient(Throwable $exception): bool
    {
        return preg_match(self::TRANSIENT, $exception->getMessage()) === 1;
    }

    /**
     * A read that failed looks like a read that found nothing: tell them apart.
     *
     * @throws BudgetLedgerException
     */
    private function checkRead(): void
    {
        if ($this->database->last_error !== '') {
            throw BudgetLedgerException::readFailed($this->database->last_error);
        }
    }

    /**
     * Run one statement.
     *
     * @param  literal-string  $statement  Written here, never built: its values go through prepare().
     * @return int Rows changed.
     *
     * @throws BudgetLedgerException
     */
    private function write(string $statement, string|int ...$values): int
    {
        $result = $this->database->query($values === [] ? $statement : (string) $this->database->prepare($statement, ...$values));

        if ($result === false) {
            throw BudgetLedgerException::writeFailed($this->database->last_error);
        }

        return (int) $result;
    }

    /**
     * A reservation, locked until the transaction ends.
     *
     * @return array<string, mixed>|null
     */
    private function locked(string $id): ?array
    {
        $row = $this->database->get_row($this->database->prepare('SELECT * FROM %i WHERE id = %s FOR UPDATE', $this->schema->ledger(), $id), ARRAY_A);
        $this->checkRead();

        return is_array($row) ? $row : null;
    }

    /**
     * The envelopes of a reservation, in the order they were locked when it was made.
     *
     * @param  array<string, mixed>  $row
     * @return list<string>
     */
    private function envelopes(array $row): array
    {
        return array_values(array_map(strval(...), (array) json_decode((string) $row['envelopes'], true)));
    }

    /**
     * Now, or some seconds from now, as stored.
     */
    private function utc(int $later = 0): string
    {
        return ($this->now)()->setTimezone(new DateTimeZone('UTC'))->modify("+{$later} seconds")->format('Y-m-d H:i:s');
    }
}
