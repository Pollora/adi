<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Port;

use Pollora\Adi\Domain\Exception\KillSwitchException;

/**
 * Whether agents are allowed to work. Null names all of them; an id names one.
 *
 * The two levels are independent: lifting the stop of all agents leaves stopped the
 * ones stopped by name. An answer is never taken from a cache, so that a process
 * that has been running for minutes sees a stop asked a second ago.
 */
interface KillSwitch
{
    /**
     * @throws KillSwitchException
     */
    public function stop(?string $agentId = null): void;

    /**
     * @throws KillSwitchException
     */
    public function resume(?string $agentId = null): void;

    /**
     * Whether this agent is stopped, by name or with all the others.
     *
     * @throws KillSwitchException When it cannot be known: the caller then does nothing.
     */
    public function stops(string $agentId): bool;
}
