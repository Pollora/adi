<?php

declare(strict_types=1);

namespace Pollora\Adi\Infrastructure\Missions;

use Pollora\Adi\Domain\Port\MissionWaker;
use Pollora\Adi\Infrastructure\WordPress\ActionSchedulerDispatcher;

/**
 * Sends a mission to the background: to Action Scheduler when a plugin brought it,
 * to WP-Cron otherwise. A wake-up that could not be sent is caught up by the sweep.
 */
final class WordPressMissionWaker implements MissionWaker
{
    private const string GROUP = 'pollora-adi';

    public function wake(string $missionRunId): void
    {
        if (ActionSchedulerDispatcher::available()) {
            if (! as_has_scheduled_action(MissionScheduler::DRIVE_HOOK, [$missionRunId], self::GROUP)) {
                as_enqueue_async_action(MissionScheduler::DRIVE_HOOK, [$missionRunId], self::GROUP);
            }

            return;
        }

        if (wp_next_scheduled(MissionScheduler::DRIVE_HOOK, [$missionRunId]) === false) {
            wp_schedule_single_event(time(), MissionScheduler::DRIVE_HOOK, [$missionRunId]);
        }
    }
}
