<?php

declare(strict_types=1);

namespace Pollora\Adi\Attributes;

use Attribute;
use Pollora\Adi\AgentBuilder;

/**
 * The abilities the agent may call. It may call no other.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final readonly class Uses implements AgentAttribute
{
    /** @var list<string> */
    private array $values;

    /**
     * @param  string  ...$values  Full ability names, `namespace/slug`.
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
        $agent->uses(...$this->values);
    }
}
