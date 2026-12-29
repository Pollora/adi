<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Port;

use Pollora\Adi\Domain\Run\Run;
use Pollora\Adi\Domain\Tool\ToolCall;

/**
 * Tells whether a call would publish something, which no agent does without a person.
 *
 * Implemented beside ToolGateway: with a gateway that does not, the effect of the
 * ability alone decides.
 */
interface PublicationCheck
{
    /**
     * Writes nothing. True too when it cannot be told.
     */
    public function publishes(ToolCall $call, Run $run): bool;
}
