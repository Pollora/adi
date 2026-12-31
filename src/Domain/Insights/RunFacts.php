<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Insights;

use Pollora\Adi\Domain\Run\RunEvent;

/**
 * What the statistics read of one run: no content is needed.
 */
final readonly class RunFacts
{
    /**
     * @param  int  $cost  In micros.
     * @param  list<RunEvent>  $events  Its changes of status, model calls and approvals, in order.
     */
    public function __construct(
        public string $agentId,
        public int $cost,
        public array $events,
    ) {}
}
