<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Port;

use Pollora\Adi\Domain\Run\Run;
use Pollora\Adi\Domain\Tool\ToolCall;
use Pollora\Adi\Domain\Tool\ToolResult;

/**
 * Tells what a write would change, and writes it down to be applied later.
 *
 * A tool gateway that cannot do this records nothing in a dry run.
 */
interface Simulation
{
    /**
     * Propose what a call would change, under the same checks as ToolGateway::execute().
     * The ability is never run. A call that cannot be proposed in full is a failure,
     * and leaves nothing to apply.
     */
    public function simulate(ToolCall $call, Run $run): ToolResult;
}
