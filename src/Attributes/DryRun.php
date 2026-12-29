<?php

declare(strict_types=1);

namespace Pollora\Adi\Attributes;

use Attribute;
use Pollora\Adi\AgentBuilder;

/**
 * The agent only proposes its changes, for a person to apply.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final readonly class DryRun implements AgentAttribute
{
    /**
     * {@inheritDoc}
     */
    public function applyTo(AgentBuilder $agent): void
    {
        $agent->dryRun();
    }
}
