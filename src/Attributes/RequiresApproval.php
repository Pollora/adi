<?php

declare(strict_types=1);

namespace Pollora\Adi\Attributes;

use Attribute;
use Pollora\Adi\AgentBuilder;

/**
 * Waits for a human before every write, or before the given abilities only.
 *
 * Destructive abilities, and those that do not declare their effect, wait for a
 * human with or without this attribute.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final readonly class RequiresApproval implements AgentAttribute
{
    /** @var list<string> */
    private array $values;

    /**
     * @param  string  ...$values  Among those the agent uses; none means every write.
     */
    public function __construct(string ...$values)
    {
        $this->values = array_values($values);
    }

    /**
     * {@inheritDoc}
     */
    public function applyTo(AgentBuilder $agent): void
    {
        $agent->requiresApproval(...$this->values);
    }
}
