<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Agent;

/**
 * A setting of an agent declared in code that the admin may change.
 */
enum AdminField: string
{
    case Enabled = 'enabled';
    case Schedule = 'schedule';
    case Budget = 'budget';
    case Approval = 'approval';
}
