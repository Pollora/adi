<?php

declare(strict_types=1);

namespace Pollora\Adi\Attributes;

use Attribute;
use Pollora\Adi\AgentBuilder;
use Pollora\Adi\Domain\Agent\Trigger;

/**
 * Starts the agent again and again.
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::IS_REPEATABLE)]
final readonly class OnSchedule implements AgentAttribute
{
    /**
     * @param  string  $recurrence  A recurrence of WP-Cron, such as `daily`.
     */
    public function __construct(private string $recurrence) {}

    /**
     * {@inheritDoc}
     */
    public function applyTo(AgentBuilder $agent): void
    {
        $agent->on(Trigger::schedule($this->recurrence));
    }
}
