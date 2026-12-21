<?php

declare(strict_types=1);

namespace Pollora\Adi\Attributes;

use Pollora\Adi\AgentBuilder;

/**
 * An attribute that sets something on an agent.
 *
 * Any attribute of the class that implements it is applied, so a project can
 * write its own, such as one that bundles its usual limits.
 */
interface AgentAttribute
{
    /**
     * Say on the builder what the attribute states.
     */
    public function applyTo(AgentBuilder $agent): void;
}
