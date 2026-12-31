<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Agent;

/**
 * What happens to a run when its budget is reached.
 */
enum OnExceed: string
{
    case Stop = 'stop';

    /** Continue on a cheaper model tier when the profile allows it, stop otherwise. */
    case Downgrade = 'downgrade';

    /** Pause until a human allows the overrun. */
    case Ask = 'ask';

    /** Continue and warn about the monthly cap. The site's own envelope still stops the run. */
    case Alert = 'alert';
}
