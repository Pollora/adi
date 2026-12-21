<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Port;

use Pollora\Adi\Domain\Run\Run;
use Pollora\Adi\Domain\Run\RunStatus;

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
     * Store a changed run, only if its stored status is still the expected one.
     *
     * @return bool False when another process changed the run first.
     */
    public function update(Run $run, RunStatus $expected): bool;
}
