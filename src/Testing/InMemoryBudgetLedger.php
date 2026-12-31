<?php

declare(strict_types=1);

namespace Pollora\Adi\Testing;

use Pollora\Adi\Domain\Agent\AgentBudget;
use Pollora\Adi\Domain\Agent\OnExceed;
use Pollora\Adi\Domain\Budget\Reservation;
use Pollora\Adi\Domain\Exception\BudgetExceededException;
use Pollora\Adi\Domain\Money;
use Pollora\Adi\Domain\Port\BudgetLedger;
use Pollora\Adi\Domain\Run\Run;

/**
 * Applies the caps of an agent to one run and to the month, for the length of a test.
 */
final class InMemoryBudgetLedger implements BudgetLedger
{
    /** @var array<string, array{reservation: Reservation, agent: string, held: bool}> */
    private array $reservations = [];

    /** @var array<string, int> */
    private array $runs = [];

    /** @var array<string, int> */
    private array $agents = [];

    /** @var array<string, int> */
    private array $peaks = [];

    public function reserve(Run $run, AgentBudget $budget, Money $amount): Reservation
    {
        foreach ([[$budget->perRun, $this->runs[$run->id] ?? 0, 'run', $run->id], [$budget->perMonth, $this->agents[$run->agentId] ?? 0, 'agent', $run->agentId]] as [$cap, $spent, $level, $key]) {
            $committed = $spent + $this->held($level, $key);

            // An agent set to warn goes past its own caps, as with the real ledger, unless it has no monthly one.
            if (($budget->onExceed !== OnExceed::Alert || ! $budget->perMonth instanceof Money) && $cap instanceof Money && $committed + $amount->micros > $cap->micros) {
                throw BudgetExceededException::for($run->id, $amount, $cap->minus(Money::micros($committed)));
            }
        }

        $reservation = new Reservation('fake-'.count($this->reservations), $run->id, $amount);
        $this->reservations[$reservation->id] = ['reservation' => $reservation, 'agent' => $run->agentId, 'held' => true];
        $this->measure($run->id);

        return $reservation;
    }

    public function debit(Reservation $reservation, Money $cost): void
    {
        $agent = $this->reservations[$reservation->id]['agent'];
        $this->runs[$reservation->runId] = ($this->runs[$reservation->runId] ?? 0) + $cost->micros;
        $this->agents[$agent] = ($this->agents[$agent] ?? 0) + $cost->micros;
        // What is booked is no longer only set aside.
        $this->reservations[$reservation->id]['held'] = false;
        // A call may cost more than was set aside for it.
        $this->measure($reservation->runId);
    }

    public function release(Reservation $reservation): void
    {
        $this->reservations[$reservation->id]['held'] = false;
    }

    /**
     * The most each run had committed at once, spent and set aside: the lowest cap
     * per run that would have let it through.
     *
     * @return array<string, Money>
     */
    public function peaks(): array
    {
        return array_map(Money::micros(...), $this->peaks);
    }

    private function measure(string $runId): void
    {
        $this->peaks[$runId] = max($this->peaks[$runId] ?? 0, ($this->runs[$runId] ?? 0) + $this->held('run', $runId));
    }

    private function held(string $level, string $key): int
    {
        $held = 0;

        foreach ($this->reservations as $one) {
            if ($one['held'] && ($level === 'run' ? $one['reservation']->runId : $one['agent']) === $key) {
                $held += $one['reservation']->amount->micros;
            }
        }

        return $held;
    }
}
