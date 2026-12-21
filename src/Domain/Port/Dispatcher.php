<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Port;

/**
 * Sends a run to the background. Nothing runs in the request that triggered it.
 */
interface Dispatcher
{
    /**
     * Queue the run. Only its id travels, so the worker reads its current state.
     */
    public function dispatch(string $runId): void;
}
