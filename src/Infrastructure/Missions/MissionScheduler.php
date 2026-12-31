<?php

declare(strict_types=1);

namespace Pollora\Adi\Infrastructure\Missions;

use Closure;
use DateTimeImmutable;
use Pollora\Adi\Application\AdvanceMission;
use Pollora\Adi\Domain\Port\MissionStore;
use Pollora\Adi\Domain\Port\MissionWaker;
use Pollora\Adi\Domain\Run\Retention;
use Pollora\Adi\Domain\Run\RunEvent;
use Pollora\Adi\Domain\Run\RunStatus;
use Pollora\Adi\Infrastructure\WordPress\HookObserver;
use Pollora\Adi\Infrastructure\WordPress\RunScheduler;
use Throwable;

/**
 * Keeps the missions moving, beside RunScheduler: wakes one when a run of its steps
 * ends, looks for those left behind, and erases what ended missions no longer keep.
 *
 * A run that ends is only heard of when its journal publishes its facts: wrap it in
 * ObservedRunJournal with a HookObserver. Without it, missions move at each sweep.
 */
final readonly class MissionScheduler
{
    /** Fired in the background with the id of one mission run. */
    public const string DRIVE_HOOK = 'pollora/adi/drive_mission';

    private const int BATCH = 200;

    /** Missions one sweep or purge looks at, at most. */
    private const int PAGES = 25;

    /**
     * Each is built only when a task asks for it, not on every page.
     *
     * @param  Closure(): MissionWorkflow  $workflow
     * @param  Closure(): AdvanceMission  $advance
     * @param  Closure(): MissionStore  $store
     * @param  Retention|Closure(): Retention  $retention  The same as the runs. A closure when it is read
     *                                                     from the database: asked only at a purge.
     */
    public function __construct(
        private Closure $workflow,
        private Closure $advance,
        private Closure $store,
        private MissionWaker $waker,
        private Retention|Closure $retention = new Retention,
    ) {}

    /**
     * Call once when your code boots, in every request.
     */
    public function register(): void
    {
        add_action(self::DRIVE_HOOK, $this->drive(...));
        add_action(HookObserver::PREFIX.'status_changed', $this->heard(...));
        add_action(RunScheduler::SWEEP_HOOK, $this->sweep(...));
        // Before the runs are purged: what a step answered is read first.
        add_action(RunScheduler::PURGE_HOOK, $this->purge(...), 5);
    }

    private function drive(mixed $missionRunId): void
    {
        if (is_string($missionRunId)) {
            $this->contained('mission', fn () => ($this->workflow)()->drive($missionRunId));
        }
    }

    /**
     * A run ended: its answer is copied at once, and its mission woken.
     */
    private function heard(mixed $event): void
    {
        if (! $event instanceof RunEvent || ! (RunStatus::tryFrom((string) ($event->details['status'] ?? ''))?->isFinal() ?? false)) {
            return;
        }

        $this->contained('mission', function () use ($event): void {
            $mission = ($this->store)()->holding($event->runId);

            if ($mission !== null) {
                $this->waker->wake($mission);
                ($this->advance)()->collect($mission);
            }
        });
    }

    private function sweep(): void
    {
        $this->contained('mission sweep', function (): void {
            $advance = ($this->advance)();

            foreach ($this->open() as $mission) {
                if ($advance->actionable($mission)) {
                    $this->waker->wake($mission);
                }
            }
        });
    }

    private function purge(): void
    {
        $this->contained('mission purge', function (): void {
            $store = ($this->store)();

            foreach ($this->open() as $mission) {
                ($this->advance)()->collect($mission);
            }

            $retention = $this->retention instanceof Closure ? ($this->retention)() : $this->retention;
            $store->erase($retention->cutoff(new DateTimeImmutable), self::BATCH);
        });
    }

    /**
     * @return iterable<string> The missions not closed, page by page: many may wait for a person.
     */
    private function open(): iterable
    {
        $store = ($this->store)();

        for ($page = 0; $page < self::PAGES; $page++) {
            $missions = $store->open(self::BATCH, $page * self::BATCH);

            yield from $missions;

            if (count($missions) < self::BATCH) {
                return;
            }
        }
    }

    /**
     * @param  Closure(): mixed  $task
     */
    private function contained(string $name, Closure $task): void
    {
        try {
            $task();
        } catch (Throwable $error) {
            // The message may hold a query or what a model answered: only what and where are logged.
            error_log(sprintf('adi: the %s met %s at %s:%d', $name, $error::class, $error->getFile(), $error->getLine()));
        }
    }
}
