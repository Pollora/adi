<?php

declare(strict_types=1);

use Pollora\Adi\AgentBuilder;
use Pollora\Adi\AgentRegistry;
use Pollora\Adi\Application\AdvanceMission;
use Pollora\Adi\Application\CancelMissionRuns;
use Pollora\Adi\Application\DecideMission;
use Pollora\Adi\Application\StartMission;
use Pollora\Adi\Application\StartRun;
use Pollora\Adi\Domain\Mission\MissionRun;
use Pollora\Adi\Domain\Model\Message;
use Pollora\Adi\Domain\Port\Dispatcher;
use Pollora\Adi\Domain\Port\MissionWaker;
use Pollora\Adi\Domain\Port\Reviewers;
use Pollora\Adi\Domain\Run\RunStatus;
use Pollora\Adi\Infrastructure\Missions\MissionWorkflow;
use Pollora\Adi\Infrastructure\Missions\WpdbWorkflowPersistence;
use Pollora\Adi\Infrastructure\WordPress\WpdbConversationStore;
use Pollora\Adi\Infrastructure\WordPress\WpdbKillSwitch;
use Pollora\Adi\Infrastructure\WordPress\WpdbMissionStore;
use Pollora\Adi\Infrastructure\WordPress\WpdbRunJournal;
use Pollora\Adi\Infrastructure\WordPress\WpdbRunStore;
use Pollora\Adi\MissionBuilder;
use Pollora\Adi\MissionRegistry;

/**
 * The parts of a mission wired on the database of the site. Runs are queued and never
 * carried: a test says how each ends.
 */
final class MissionSite
{
    /** @var list<string> Missions asked to be looked at again. */
    public array $woken = [];

    public bool $dies = false;

    /** Stop the whole process at the next dispatch, as a crash would. */
    public bool $exits = false;

    public readonly AgentRegistry $agents;

    public readonly MissionRegistry $missions;

    public readonly WpdbMissionStore $store;

    public readonly WpdbRunStore $runs;

    public readonly StartMission $start;

    public readonly AdvanceMission $advance;

    public readonly DecideMission $decide;

    public readonly MissionWorkflow $workflow;

    public readonly MissionWaker $waker;

    public function __construct(private readonly wpdb $database)
    {
        $this->agents = new AgentRegistry;

        foreach (['one', 'two', 'three'] as $agent) {
            $this->agents->add((new AgentBuilder($agent))->instructions('Do it.'));
        }

        $this->missions = new MissionRegistry;
        $this->store = new WpdbMissionStore($database);
        $this->runs = new WpdbRunStore($database);
        $kill = new WpdbKillSwitch($database);
        $cancel = new CancelMissionRuns($this->runs, new WpdbRunJournal($database));
        $dispatcher = new class($this) implements Dispatcher
        {
            public function __construct(private readonly MissionSite $site) {}

            public function dispatch(string $runId): void
            {
                if ($this->site->exits) {
                    // Killed, as by the server: no destructor, no finally, nothing put in order.
                    posix_kill(getmypid(), 9);
                }

                if ($this->site->dies) {
                    $this->site->dies = false;

                    throw new Error('The process stopped here.');
                }
            }
        };
        $this->waker = new class($this) implements MissionWaker
        {
            public function __construct(private readonly MissionSite $site) {}

            public function wake(string $missionRunId): void
            {
                $this->site->woken[] = $missionRunId;
            }
        };
        $this->advance = new AdvanceMission($this->missions, $this->store, $this->runs, new WpdbConversationStore($database), new StartRun($this->agents, $this->runs, $dispatcher, $kill), $cancel);
        $this->start = new StartMission($this->missions, $this->agents, $this->store, $kill, $this->waker);
        $this->decide = new DecideMission($this->store, new class implements Reviewers
        {
            public function isPerson(int $userId): bool
            {
                return $userId !== 99;
            }

            public function mayApprove(int $userId): bool
            {
                return $userId !== 98;
            }
        }, $cancel, $this->waker, true);
        $this->workflow = new MissionWorkflow($this->advance, $this->store, new WpdbWorkflowPersistence($database), 2);
    }

    public function declare(): void
    {
        $this->missions->add((new MissionBuilder('digest'))
            ->step('left', 'one')
            ->step('right', 'two')
            ->checkpoint('review', 'Go on?', ['left', 'right'])
            ->step('last', 'three', ['review'], static fn (array $results): array => ['notes' => $results['left']]));
    }

    /**
     * Drive a new mission to where its first steps wait for their runs.
     */
    public function begin(string $mission = 'digest', ?int $by = 1): string
    {
        $id = $this->start->start($mission, $by)->id;
        $this->workflow->drive($id);

        return $id;
    }

    public function mission(string $id): MissionRun
    {
        return $this->store->find($id) ?? throw new RuntimeException('No mission.');
    }

    public function end(string $missionId, string $step, string $answer = 'ok', RunStatus $status = RunStatus::Completed): string
    {
        $run = $this->runs->find((string) $this->mission($missionId)->steps[$step]->runId) ?? throw new RuntimeException('No run.');
        $conversations = new WpdbConversationStore($this->database);
        $conversations->append($run->id, 0, Message::user('task'));
        $conversations->append($run->id, 1, Message::model($answer));
        $running = $this->runs->update($run->become(RunStatus::Running, new DateTimeImmutable));
        $this->runs->update($running->become($status, new DateTimeImmutable));

        return $run->id;
    }

    /**
     * @return array<string, string> The status of each step.
     */
    public function steps(string $id): array
    {
        return array_map(static fn ($step): string => $step->status->value, $this->mission($id)->steps);
    }

    public function count(string $table): int
    {
        return (int) $this->database->get_var($this->database->prepare('SELECT COUNT(*) FROM %i', $this->database->prefix.$table));
    }
}
