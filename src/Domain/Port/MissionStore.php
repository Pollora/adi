<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Port;

use DateTimeImmutable;
use Pollora\Adi\Domain\Exception\MissionException;
use Pollora\Adi\Domain\Mission\MissionRun;

/**
 * Keeps the missions at work: the one truth about where they stand.
 */
interface MissionStore
{
    /**
     * @throws MissionException
     */
    public function add(MissionRun $run): void;

    /**
     * @throws MissionException When it cannot be read.
     */
    public function find(string $id): ?MissionRun;

    /**
     * Write over the revision that was read.
     *
     * @return MissionRun|null The run as written, or null when another write came first.
     *
     * @throws MissionException
     */
    public function update(MissionRun $run): ?MissionRun;

    /**
     * The mission a step of which is carried by a run, unless it is over.
     *
     * @throws MissionException
     */
    public function holding(string $runId): ?string;

    /**
     * @return list<string> Missions not closed, the longest unchanged first: those at
     *                      work, and those over with something left to tidy.
     *
     * @throws MissionException
     */
    public function open(int $limit, int $offset = 0): array;

    /**
     * Nothing of this mission is left open: it is not looked at again.
     *
     * @throws MissionException
     */
    public function close(string $id): void;

    /**
     * @return list<MissionRun> The latest first.
     *
     * @throws MissionException
     */
    public function latest(int $limit, int $offset = 0): array;

    public function total(): int;

    /**
     * Take the content off the missions that ended up to a moment.
     *
     * @return bool Whether more are left than the limit let it see to.
     *
     * @throws MissionException
     */
    public function erase(DateTimeImmutable $endedBefore, int $limit): bool;
}
