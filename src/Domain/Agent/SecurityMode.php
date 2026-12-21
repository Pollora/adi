<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Agent;

/**
 * How an agent is protected against instructions hidden in the content it reads.
 */
enum SecurityMode: string
{
    /** The usual loop. For agents that read trusted content only. */
    case Standard = 'standard';

    /** The model picks from a closed list of actions and never sees their results. */
    case ActionSelector = 'action_selector';

    /** The calls are fixed before any data is read. Data may change arguments, not add calls. */
    case PlanThenExecute = 'plan_then_execute';

    /** A model without tools reads the untrusted content and returns a structured value. */
    case DualModel = 'dual_model';
}
