<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Port;

use Pollora\Adi\Domain\Exception\KillSwitchException;

/**
 * Says whether the stop of all agents is on. KillSwitch::stops() says it of one.
 */
interface StopState
{
    /**
     * @throws KillSwitchException
     */
    public function stopsAll(): bool;
}
