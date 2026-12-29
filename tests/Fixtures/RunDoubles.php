<?php

declare(strict_types=1);

namespace Pollora\Adi\Tests\Fixtures;

use Closure;
use DateTimeImmutable;
use Pollora\Adi\Domain\Agent\AgentBudget;
use Pollora\Adi\Domain\Agent\TaskProfile;
use Pollora\Adi\Domain\Budget\Reservation;
use Pollora\Adi\Domain\Exception\BudgetExceededException;
use Pollora\Adi\Domain\Model\Message;
use Pollora\Adi\Domain\Model\ModelPrice;
use Pollora\Adi\Domain\Model\ModelRef;
use Pollora\Adi\Domain\Model\ModelRequest;
use Pollora\Adi\Domain\Model\ModelResponse;
use Pollora\Adi\Domain\Model\TokenUsage;
use Pollora\Adi\Domain\Money;
use Pollora\Adi\Domain\Port\BudgetLedger;
use Pollora\Adi\Domain\Port\ConversationStore;
use Pollora\Adi\Domain\Port\Dispatcher;
use Pollora\Adi\Domain\Port\KillSwitch;
use Pollora\Adi\Domain\Port\ModelGateway;
use Pollora\Adi\Domain\Port\ModelRouter;
use Pollora\Adi\Domain\Port\PricingSource;
use Pollora\Adi\Domain\Port\Reviewers;
use Pollora\Adi\Domain\Port\RunJournal;
use Pollora\Adi\Domain\Port\RunStore;
use Pollora\Adi\Domain\Port\ToolGateway;
use Pollora\Adi\Domain\Run\Run;
use Pollora\Adi\Domain\Run\RunEvent;
use Pollora\Adi\Domain\Run\RunEventType;
use Pollora\Adi\Domain\Run\RunStatus;
use Pollora\Adi\Domain\Tool\ToolCall;
use Pollora\Adi\Domain\Tool\ToolDefinition;
use Pollora\Adi\Domain\Tool\ToolEffect;
use Pollora\Adi\Domain\Tool\ToolResult;
use Pollora\Adi\Testing\InMemoryApprovalStore;
use RuntimeException;

/**
 * Everything a run touches, in memory, and what it did with it.
 */
final class RunDoubles implements BudgetLedger, ConversationStore, Dispatcher, KillSwitch, ModelGateway, ModelRouter, PricingSource, Reviewers, RunJournal, RunStore, ToolGateway
{
    /** @var array<string, Run> */
    public array $runs = [];

    public InMemoryApprovalStore $approvals;

    /** @var list<int> Users that run agents. */
    public array $agentUsers = [];

    /** @var list<RunEvent> */
    public array $events = [];

    /** @var array<string, list<Message>> */
    public array $conversations = [];

    /** @var list<string> */
    public array $dispatched = [];

    /** @var array<string, true> Stopped agents; `*` for all of them. */
    public array $stopped = [];

    /** @var list<ModelRequest> */
    public array $requests = [];

    /** @var list<ModelResponse|Closure(ModelRequest): ModelResponse|\Throwable> Given out in order. */
    public array $answers = [];

    /** @var list<string> Abilities run. */
    public array $executed = [];

    /** @var list<ModelRef> */
    public array $models;

    /** @var array<string, ToolEffect> */
    public array $abilities = ['site/read' => ToolEffect::Reads, 'site/write' => ToolEffect::Writes, 'site/delete' => ToolEffect::Destructive];

    /** @var array<string, bool> Reservations, and whether each was released. */
    public array $reservations = [];

    public Money $spent;

    public ?Money $room = null;

    public ?\Throwable $debitFails = null;

    public ?\Throwable $dispatchFails = null;

    /** Every update is refused, as when another process wrote the run first. */
    public bool $updateRefused = false;

    /** @var Closure(ToolCall): void|null */
    public ?Closure $onExecute = null;

    /** @var list<int> */
    public array $withoutRight = [];

    public function __construct()
    {
        $this->spent = Money::zero();
        $this->approvals = new InMemoryApprovalStore($this);
        $this->models = [new ModelRef('one', 'first'), new ModelRef('two', 'second')];
    }

    /**
     * @return list<string>
     */
    public function journalled(RunEventType $type): array
    {
        return array_values(array_map(
            static fn (RunEvent $event): string => (string) ($event->details['ability'] ?? $event->details['model'] ?? $event->details['status'] ?? ''),
            array_filter($this->events, static fn (RunEvent $event): bool => $event->type === $type),
        ));
    }

    public function isPerson(int $userId): bool
    {
        return $userId > 0 && ! in_array($userId, $this->agentUsers, true);
    }

    public function mayApprove(int $userId): bool
    {
        return ! in_array($userId, $this->withoutRight, true);
    }

    public function add(Run $run): bool
    {
        foreach ($this->runs as $stored) {
            if ($stored->key->equals($run->key)) {
                return false;
            }
        }

        $this->runs[$run->id] = $run;

        return true;
    }

    public function find(string $id): ?Run
    {
        return $this->runs[$id] ?? null;
    }

    public function update(Run $run): ?Run
    {
        if ($this->updateRefused || $this->runs[$run->id]->revision !== $run->revision) {
            return null;
        }

        return $this->runs[$run->id] = $run->atRevision($run->revision + 1);
    }

    public function take(Run $running, int $limit): ?Run
    {
        $busy = count(array_filter($this->runs, static fn (Run $run): bool => $run->agentId === $running->agentId && $run->status === RunStatus::Running));

        return $busy >= $limit ? null : $this->update($running);
    }

    public function stop(?string $agentId = null): void
    {
        $this->stopped[$agentId ?? '*'] = true;
    }

    public function resume(?string $agentId = null): void
    {
        unset($this->stopped[$agentId ?? '*']);
    }

    public function stops(string $agentId): bool
    {
        return isset($this->stopped['*']) || isset($this->stopped[$agentId]);
    }

    public function waiting(?string $agentId, int $limit): array
    {
        $waiting = array_filter($this->runs, static fn (Run $run): bool => in_array($run->status, [RunStatus::Queued, RunStatus::AwaitingApproval], true)
            && ($agentId === null || $run->agentId === $agentId));

        return array_slice(array_keys($waiting), 0, $limit);
    }

    public function record(RunEvent $event): void
    {
        $this->events[] = $event;
    }

    public function of(string $runId): array
    {
        return $this->conversations[$runId] ?? [];
    }

    public function append(string $runId, int $position, Message $message): void
    {
        if ($position !== count($this->of($runId))) {
            throw new RuntimeException('Place already written.');
        }

        $this->conversations[$runId][] = $message;
    }

    public function idle(RunStatus $status, DateTimeImmutable $since, int $limit): array
    {
        $idle = array_filter($this->runs, static fn (Run $run): bool => $run->status === $status && $run->changedAt <= $since);

        // Longest idle first, as the store does; a stable sort keeps the order runs were added in.
        uasort($idle, static fn (Run $one, Run $other): int => $one->changedAt <=> $other->changedAt);

        return array_slice(array_keys($idle), 0, $limit);
    }

    public function dispatch(string $runId): void
    {
        if ($this->dispatchFails instanceof \Throwable) {
            throw $this->dispatchFails;
        }

        $this->dispatched[] = $runId;
    }

    public function candidates(TaskProfile $profile): array
    {
        return $this->models;
    }

    public function priceOf(ModelRef $model): ?ModelPrice
    {
        return $model->model === 'unpriced' ? null : new ModelPrice(Money::of(1), Money::of(2));
    }

    public function send(ModelRequest $request): ModelResponse
    {
        $this->requests[] = $request;
        $answer = array_shift($this->answers) ?? throw new RuntimeException('No answer left.');

        if ($answer instanceof Closure) {
            $answer = $answer($request);
        }

        return $answer instanceof ModelResponse ? $answer : throw $answer;
    }

    public function describe(array $abilities): array
    {
        return array_values(array_map(
            fn (string $ability): ToolDefinition => new ToolDefinition($ability, $ability, effect: $this->abilities[$ability]),
            array_filter($abilities, fn (string $ability): bool => isset($this->abilities[$ability])),
        ));
    }

    public function execute(ToolCall $call, Run $run): ToolResult
    {
        // What is journalled when the tool starts is what a crash would leave behind.
        $last = $this->events[array_key_last($this->events)];

        if ($last->type !== RunEventType::ToolStarted || $last->details['ability'] !== $call->ability) {
            throw new RuntimeException('A tool ran before it was written down.');
        }

        $this->executed[] = $call->ability;
        ($this->onExecute ?? static fn (): null => null)($call);

        return ToolResult::success($call, 'done');
    }

    public function reserve(Run $run, AgentBudget $budget, Money $amount): Reservation
    {
        if ($this->room instanceof Money && $amount->isGreaterThan($this->room)) {
            throw BudgetExceededException::for($run->id, $amount, $this->room);
        }

        $id = 'reservation-'.count($this->reservations);
        $this->reservations[$id] = false;

        return new Reservation($id, $run->id, $amount);
    }

    public function debit(Reservation $reservation, Money $cost): void
    {
        if ($this->debitFails instanceof \Throwable) {
            throw $this->debitFails;
        }

        $this->spent = $this->spent->plus($cost);
    }

    public function release(Reservation $reservation): void
    {
        $this->reservations[$reservation->id] = true;
    }

    /** An answer of the first model, costing 30 micros. */
    public static function says(string $text = 'Done.', ToolCall ...$calls): ModelResponse
    {
        return new ModelResponse(new ModelRef('one', 'first'), $text, new TokenUsage(10, 10), array_values($calls));
    }
}
