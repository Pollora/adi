<?php

declare(strict_types=1);

namespace Pollora\Adi\Application;

use Closure;
use DateTimeImmutable;
use Pollora\Adi\AgentRegistry;
use Pollora\Adi\Domain\Exception\AgentStoppedException;
use Pollora\Adi\Domain\Exception\MissionException;
use Pollora\Adi\Domain\Mission\MissionRun;
use Pollora\Adi\Domain\Mission\MissionStep;
use Pollora\Adi\Domain\Mission\StepKind;
use Pollora\Adi\Domain\Mission\StepState;
use Pollora\Adi\Domain\Port\KillSwitch;
use Pollora\Adi\Domain\Port\MissionStore;
use Pollora\Adi\Domain\Port\MissionWaker;
use Pollora\Adi\Domain\Uuid;
use Pollora\Adi\MissionRegistry;

/**
 * Admits a mission. The caller has checked that this person may give tasks.
 */
final readonly class StartMission
{
    /** @var Closure(): DateTimeImmutable */
    private Closure $now;

    /**
     * @param  (Closure(): DateTimeImmutable)|null  $now  The clock.
     */
    public function __construct(
        private MissionRegistry $missions,
        private AgentRegistry $agents,
        private MissionStore $store,
        private KillSwitch $killSwitch,
        private MissionWaker $waker,
        ?Closure $now = null,
    ) {
        $this->now = $now ?? static fn (): DateTimeImmutable => new DateTimeImmutable;
    }

    /**
     * @param  int|null  $initiatedBy  Whose rights bound every run of the mission.
     * @param  bool  $delegated  See Run.
     *
     * @throws MissionException
     * @throws AgentStoppedException When one of its agents is missing, off or stopped.
     */
    public function start(string $missionId, ?int $initiatedBy = null, bool $dryRun = false, bool $delegated = false): MissionRun
    {
        $mission = $this->missions->get($missionId) ?? throw MissionException::unknown($missionId);

        // Better said now than after half the work was paid for.
        foreach ($mission->steps as $step) {
            if ($step->kind === StepKind::Agent && (! $this->agents->has($step->agent) || ! $this->agents->isEnabled($step->agent) || $this->killSwitch->stops($step->agent))) {
                throw AgentStoppedException::named($step->agent);
            }
        }

        $now = ($this->now)();
        $run = new MissionRun(
            Uuid::v4(),
            $mission->id,
            $mission->label,
            array_column(array_map(static fn (MissionStep $step): array => [$step->id, StepState::of($step)], $mission->steps), 1, 0),
            $initiatedBy,
            $now,
            $now,
            $dryRun,
            delegated: $delegated,
        );

        $this->store->add($run);
        $this->waker->wake($run->id);

        return $run;
    }
}
