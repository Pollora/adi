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
    ): ?Run {
        $this->agents->get($agentId);

        if ($this->killSwitch->stops($agentId)) {
            throw AgentStoppedException::named($agentId);
        }

        $run = Run::queue(
            $this->uuid(),
            $agentId,
            $trigger,
            IdempotencyKey::for($agentId, $trigger, $object, $inputs, $occurrence),
            ($this->now)(),
            $inputs,
            $initiatedBy,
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

    /**
     * A random UUID, version 4.
     */
    private function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
