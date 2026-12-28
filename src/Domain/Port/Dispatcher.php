<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Port;

use Pollora\Adi\Domain\Exception\DispatchException;

/**
 * Sends a run to the background. Nothing runs in the request that triggered it.
 */
interface Dispatcher
{
    /**
     * Queue the run. Only its id travels, so the worker reads its current state.
     * Asking again for a run already waiting does nothing.
     *
     * @throws DispatchException When nothing will carry the run.
     */
    public function dispatch(string $runId): void;
}
