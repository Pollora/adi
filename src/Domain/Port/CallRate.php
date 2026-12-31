<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Port;

/**
 * Caps how often models are called.
 */
interface CallRate
{
    /**
     * Count one call of an agent now, unless a cap is reached.
     *
     * @return int Seconds to wait before asking again; 0 when the call was counted.
     */
    public function take(string $agentId): int;
}
