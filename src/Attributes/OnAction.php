<?php

declare(strict_types=1);

namespace Pollora\Adi\Attributes;

use Attribute;
use Pollora\Adi\AgentBuilder;
use Pollora\Adi\Domain\Agent\Trigger;

/**
 * Starts the agent when a WordPress action fires.
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::IS_REPEATABLE)]
final readonly class OnAction implements AgentAttribute
{
    /**
     * @param  string  $hook  Name of the action.
     * @param  string  $when  Start only when its first argument is this; empty for any.
     */
    public function __construct(private string $hook, private string $when = '') {}

    /**
     * {@inheritDoc}
     */
    public function applyTo(AgentBuilder $agent): void
    {
        $agent->on(Trigger::action($this->hook, $this->when));
    }
}
