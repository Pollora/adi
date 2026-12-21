<?php

declare(strict_types=1);

namespace Pollora\Adi\Attributes;

use Attribute;
use Pollora\Adi\AgentBuilder;

/**
 * Expects a structured answer, described by the properties of a class.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final readonly class Output implements AgentAttribute
{
    /**
     * @param  class-string  $class  The class.
     */
    public function __construct(private string $class) {}

    /**
     * {@inheritDoc}
     */
    public function applyTo(AgentBuilder $agent): void
    {
        $agent->output($this->class);
    }
}
