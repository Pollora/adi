<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Port;

use Pollora\Adi\Domain\Change\Change;
use Pollora\Adi\Domain\Run\Run;
use Pollora\Adi\Domain\Tool\ToolCall;

/**
 * Says what a call would change, for who is asked to approve it. Nothing is written
 * or recorded.
 */
interface ChangePreview
{
    /**
     * @return list<Change>|null Null when it cannot be foreseen: the arguments are then all there is.
     */
    public function preview(ToolCall $call, Run $run): ?array;
}
