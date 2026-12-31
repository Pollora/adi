<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Agent;

/**
 * What starts a run.
 */
enum TriggerType: string
{
    case Action = 'action';
    case Schedule = 'schedule';
    case Command = 'command';
    case Manual = 'manual';
    case Mission = 'mission';
    /** A reference case, run to measure a model. */
    case Evaluation = 'evaluation';
}
