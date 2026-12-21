<?php

declare(strict_types=1);

namespace Pollora\Adi\Attributes;

use Attribute;
use Pollora\Adi\AgentBuilder;
use Pollora\Adi\Domain\Agent\SecurityMode;

/**
 * How the agent is protected against instructions hidden in what it reads.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final readonly class Security implements AgentAttribute
{
    /**
     * @param  SecurityMode  $mode  The protection.
     */
    public function __construct(private SecurityMode $mode) {}

    /**
     * {@inheritDoc}
     */
    public function applyTo(AgentBuilder $agent): void
    {
        $agent->security($this->mode);
    }
}
