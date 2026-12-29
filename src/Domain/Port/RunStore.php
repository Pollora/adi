<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Port;

use DateTimeImmutable;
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
     * Store a changed run, only if nobody stored it since it was read. Otherwise
     * a slower writer would put back the status or the cost it had read.
     *
     * @return Run|null The run to carry on with, or null when another process changed it first.
     */
    public function update(Run $run): ?Run;

    /**
     * Move a waiting run to running, unless its agent already has $limit runs running.
     *
     * Counting and moving are one operation per agent: two processes that take a run of the
     * same agent at once never both see room for the last place. A run that is refused stays
     * as it was, and the sweep sends it again.
     *
     * @param  Run  $running  A queued or approved run as it was read, already become running.
     * @return Run|null The run to carry on with, or null when it was changed, or the agent is full.
     */
    public function take(Run $running, int $limit): ?Run;

    /**
     * The runs not started or waiting for an approval, oldest first: those that can be
     * cancelled before anything more happens.
     *
     * @param  string|null  $agentId  One agent, or null for all of them.
     * @return list<string>
     */
    public function waiting(?string $agentId, int $limit): array;

    /**
     * The runs in a status that nothing has changed since a moment, longest idle first.
     * Ids only, so that one run that cannot be read does not hide the others.
     *
     * @return list<string>
     */
    public function idle(RunStatus $status, DateTimeImmutable $since, int $limit): array;
}
