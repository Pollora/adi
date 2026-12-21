<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Port;

use Pollora\Adi\Domain\Run\Run;
use Pollora\Adi\Domain\Tool\ToolCall;
use Pollora\Adi\Domain\Tool\ToolDefinition;
use Pollora\Adi\Domain\Tool\ToolResult;

/**
 * Reaches the abilities of the site.
 */
interface ToolGateway
{
    /**
     * Describe abilities as tools. One that is not registered is left out.
     *
     * @param  list<string>  $abilities
     * @return list<ToolDefinition>
     */
    public function describe(array $abilities): array;

    /**
     * Run a tool as the agent's user, within the rights of whoever initiated the run.
     *
     * The caller has already checked that the agent may use the ability and that
     * any approval was given. A refusal or an error is returned, not thrown.
     */
    public function execute(ToolCall $call, Run $run): ToolResult;
}
