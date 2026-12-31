<?php

declare(strict_types=1);

namespace Pollora\Adi\Infrastructure\Missions;

use Closure;
use NeuronAI\Workflow\Events\StopEvent;
use NeuronAI\Workflow\Node;
use NeuronAI\Workflow\WorkflowState;

/**
 * Moves the mission forward, then pauses or stops.
 *
 * @internal
 */
final class AdvanceNode extends Node
{
    /**
     * @param  Closure(): bool  $advance  Whether the mission is over.
     */
    public function __construct(private readonly Closure $advance) {}

    public function __invoke(AdvanceEvent $event, WorkflowState $state): PauseEvent|StopEvent
    {
        return ($this->advance)() ? new StopEvent : new PauseEvent;
    }
}
