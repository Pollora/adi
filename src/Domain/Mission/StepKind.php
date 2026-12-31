<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Mission;

/**
 * What a step of a mission is.
 */
enum StepKind: string
{
    /** An agent carries out a task. */
    case Agent = 'agent';

    /** A person says whether the mission goes on. */
    case Checkpoint = 'checkpoint';
}
