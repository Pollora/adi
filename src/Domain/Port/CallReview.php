<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Port;

use Pollora\Adi\Domain\Run\Run;
use Pollora\Adi\Domain\Tool\ToolCall;

/**
 * Says whether arguments a person wrote could be given to an ability, before they
 * are approved. Nothing is written.
 */
interface CallReview
{
    /**
     * @param  int  $editorId  Who wrote the arguments: they need the right to do this themselves.
     * @return string|null Why the call would be refused, or null.
     */
    public function refusalOfEdit(ToolCall $call, Run $run, int $editorId): ?string;
}
