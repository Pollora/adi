<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Port;

use Pollora\Adi\Domain\Run\Run;

/**
 * Keeps runs.
 */
interface RunStore
{
    /**
     * Store a new run, unless one already holds its idempotency key.
     *
     * The check and the write are one atomic operation.
     *
     * @return bool False when the run is a duplicate and was not stored.
     */
    public function add(Run $run): bool;

    /**
     * The run with this id, or null when there is none.
     */
    public function find(string $id): ?Run;

    /**
     * Store a changed run, only if nobody stored it since it was read. Otherwise
     * a slower writer would put back the status or the cost it had read.
     *
     * @return Run|null The run to carry on with, or null when another process changed it first.
     */
    public function update(Run $run): ?Run;
}
