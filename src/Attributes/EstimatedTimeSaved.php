<?php

declare(strict_types=1);

namespace Pollora\Adi\Attributes;

use Attribute;
use Pollora\Adi\AgentBuilder;

/**
 * The time a person would have spent on one job of the agent, as estimated by who
 * declares it. Reports multiply it by the jobs done.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final readonly class EstimatedTimeSaved implements AgentAttribute
{
    public function __construct(public int $minutes) {}

    /**
     * {@inheritDoc}
     */
    public function applyTo(AgentBuilder $agent): void
    {
        $agent->timeSaved($this->minutes);
    }
}
