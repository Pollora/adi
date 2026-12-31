<?php

declare(strict_types=1);

namespace Pollora\Adi\Infrastructure\Missions;

use NeuronAI\Workflow\Node;
use NeuronAI\Workflow\WorkflowState;

/**
 * Waits until the mission is woken. It does nothing else: a node run again must reach
 * the same wait first, whatever changed meanwhile.
 *
 * @internal
 */
final class PauseNode extends Node
{
    public const string SIGNAL = 'adi.mission';

    public function __invoke(PauseEvent $event, WorkflowState $state): AdvanceEvent
    {
        $this->awaitEvent(self::SIGNAL);

        return new AdvanceEvent;
    }
}
