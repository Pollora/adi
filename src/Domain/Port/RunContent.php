<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Port;

use DateTimeImmutable;

/**
 * What ended runs still hold of what they handled.
 */
interface RunContent
{
    /**
     * Erase the content of runs ended up to a moment: inputs, reason, conversation,
     * details of facts and of approvals. Runs, facts and decisions stay.
     *
     * A run that has not ended is never touched: it needs its content to go on.
     *
     * @param  int  $limit  How many of each to erase at most.
     * @return bool Whether some may be left.
     */
    public function erase(DateTimeImmutable $endedBefore, int $limit): bool;
}
