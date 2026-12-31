<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Mission;

/**
 * Where a mission stands.
 */
enum MissionStatus: string
{
    case Running = 'running';

    /** Nothing works: a checkpoint waits for a person. */
    case Waiting = 'waiting';
    case Completed = 'completed';
    case Failed = 'failed';
    case Cancelled = 'cancelled';

    public function isOver(): bool
    {
        return in_array($this, [self::Completed, self::Failed, self::Cancelled], true);
    }
}
