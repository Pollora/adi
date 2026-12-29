<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Port;

use Pollora\Adi\Domain\Change\RecordedChange;
use Pollora\Adi\Domain\Run\Run;
use Pollora\Adi\Domain\Tool\ToolCall;
use Pollora\Adi\Domain\Tool\ToolResult;

/**
 * Makes the calls a dry run proposed, under the same checks as ToolGateway::execute().
 */
interface ChangesetApplication
{
    /**
     * Why a call could not be applied as proposed, or null when it could: it must
     * still change the same objects, from the same values to the same values.
     * Writes nothing.
     *
     * @param  non-empty-list<RecordedChange>  $proposed  The changes of the call, in their order.
     */
    public function refusal(ToolCall $call, Run $run, array $proposed): ?string;

    /**
     * Make the call, once, and keep what it did in the records of what was proposed.
     * Checked again first: a refusal writes nothing and is a failure.
     *
     * @param  non-empty-list<RecordedChange>  $proposed
     */
    public function apply(ToolCall $call, Run $run, array $proposed): ToolResult;
}
