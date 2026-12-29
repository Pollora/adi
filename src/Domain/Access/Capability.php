<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Access;

/**
 * What a person may do with agents.
 *
 * Configuring agents and approving what they do are separate rights. No agent
 * holds any of them.
 */
enum Capability: string
{
    /** Read the dashboard and the journal. */
    case View = 'adi_view';

    /** Give a task to an agent that exists. */
    case RunTasks = 'adi_run_tasks';

    /** Approve or refuse what an agent asks. */
    case Approve = 'adi_approve';

    /** Create and change agents and missions. */
    case ManageAgents = 'adi_manage_agents';

    /** Set budgets and prices. */
    case ManageBudgets = 'adi_manage_budgets';

    /** Stop agents and let them work again. */
    case KillSwitch = 'adi_kill_switch';
}
