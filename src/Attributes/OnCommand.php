<?php

declare(strict_types=1);

namespace Pollora\Adi\Attributes;

use Attribute;
use Pollora\Adi\AgentBuilder;
use Pollora\Adi\Domain\Agent\Trigger;

/**
 * Lets the agent be started from the command line, with `wp adi run <agent>`.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final readonly class OnCommand implements AgentAttribute
{
    /**
     * {@inheritDoc}
     */
    public function applyTo(AgentBuilder $agent): void
    {
        $agent->on(Trigger::command('run'));
    }
}
