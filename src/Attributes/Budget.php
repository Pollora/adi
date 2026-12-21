<?php

declare(strict_types=1);

namespace Pollora\Adi\Attributes;

use Attribute;
use Pollora\Adi\AgentBuilder;
use Pollora\Adi\Domain\Agent\OnExceed;

/**
 * What the agent may spend, in the site's budget currency.
 *
 * A cap left out leaves that level to the site's own envelope.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final readonly class Budget implements AgentAttribute
{
    /**
     * @param  float|int|null  $perRun  Cap of one run.
     * @param  float|int|null  $perMonth  Cap of a month.
     * @param  OnExceed|null  $onExceed  What happens when a cap is reached; the run stops by default.
     */
    public function __construct(
        private float|int|null $perRun = null,
        private float|int|null $perMonth = null,
        private ?OnExceed $onExceed = null,
    ) {}

    /**
     * {@inheritDoc}
     */
    public function applyTo(AgentBuilder $agent): void
    {
        $agent->budget($this->perRun, $this->perMonth, $this->onExceed);
    }
}
