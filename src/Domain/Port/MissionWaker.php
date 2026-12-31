<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Port;

/**
 * Has a mission looked at again, in the background.
 */
interface MissionWaker
{
    public function wake(string $missionRunId): void;
}
