<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Mission;

/**
 * Where a step of a mission stands.
 */
enum StepStatus: string
{
    case Pending = 'pending';
    case Running = 'running';

    /** A checkpoint a person has not decided yet. */
    case Waiting = 'waiting';
    case Done = 'done';
    case Failed = 'failed';

    /** Never started: the mission ended first. */
    case Skipped = 'skipped';
}
