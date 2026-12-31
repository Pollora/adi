<?php

declare(strict_types=1);

namespace Pollora\Adi\Application;

use Closure;
use DateTimeImmutable;
use Pollora\Adi\AgentRegistry;
use Pollora\Adi\Domain\Agent\Trigger;
use Pollora\Adi\Domain\Exception\AgentNotFoundException;
use Pollora\Adi\Domain\Exception\AgentStoppedException;
use Pollora\Adi\Domain\Exception\DispatchException;
use Pollora\Adi\Domain\Exception\InvalidRunInputException;
use Pollora\Adi\Domain\Port\Dispatcher;
use Pollora\Adi\Domain\Port\KillSwitch;
use Pollora\Adi\Domain\Port\RunStore;
use Pollora\Adi\Domain\Run\IdempotencyKey;
use Pollora\Adi\Domain\Run\Run;
use Pollora\Adi\Domain\Uuid;

/**
 * Admits the work a trigger asks for. Nothing of it runs here.
 */
final readonly class StartRun
{
    /** @var Closure(): DateTimeImmutable */
    private Closure $now;

    /**
     * @param  (Closure(): DateTimeImmutable)|null  $now  The clock.
     */
    public function __construct(
        private AgentRegistry $agents,
        private RunStore $runs,
        private Dispatcher $dispatcher,
        private KillSwitch $killSwitch,
        ?Closure $now = null,
    ) {
        $this->now = $now ?? static fn (): DateTimeImmutable => new DateTimeImmutable;
    }

    /**
     * Store the run and send it to the background.
     *
     * @param  array<array-key, mixed>  $inputs  What the agent works on. The model reads it as data.
     * @param  int|null  $initiatedBy  The user who asked, whose rights then bound the run; 0 for a visitor.
     * @param  string  $object  See IdempotencyKey::for().
     * @param  string  $occurrence  See IdempotencyKey::for().
     * @param  bool  $dryRun  Propose the writes instead of making them. An agent that only
     *                        simulates does so whatever is said here.
     * @param  string|null  $id  A UUID chosen beforehand, so that who asks can tell the run apart
     *                           even when it stops before hearing the answer.
     * @param  bool  $delegated  See Run.
     * @return Run|null The queued run, or null when the same work already has one.
     *
     * @throws AgentNotFoundException
     * @throws AgentStoppedException
     * @throws InvalidRunInputException
     */
    public function start(
        string $agentId,
        Trigger $trigger,
        array $inputs = [],
        ?int $initiatedBy = null,
        string $object = '',
        string $occurrence = '',
        bool $dryRun = false,
        ?string $id = null,
        bool $delegated = false,
    ): ?Run {
        $dryRun = $this->agents->get($agentId)->policy->dryRun || $dryRun;

        if ($this->killSwitch->stops($agentId) || ! $this->agents->isEnabled($agentId)) {
            throw AgentStoppedException::named($agentId);
        }

        $run = Run::queue(
            $id ?? Uuid::v4(),
            $agentId,
            $trigger,
            IdempotencyKey::for($agentId, $trigger, $object, $inputs, $occurrence, $dryRun),
            ($this->now)(),
            $inputs,
            $initiatedBy,
            $dryRun,
            $delegated,
        );

        if (! $this->runs->add($run)) {
            return null;
        }

        try {
            $this->dispatcher->dispatch($run->id);
        } catch (DispatchException) {
            // The run is stored: the sweep sends it again. Failing here would make the caller
            // ask again, and be told the work already has a run.
        }

        return $run;
    }
}
