<?php

declare(strict_types=1);

namespace Pollora\Adi\Attributes;

use Attribute;
use Pollora\Adi\AgentBuilder;
use Pollora\Adi\Domain\Agent\AdminField;

/**
 * The settings the admin may change. The others stay as declared.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final readonly class AdminEditable implements AgentAttribute
{
    /** @var list<AdminField> */
    private array $values;

    /**
     * @param  AdminField  ...$values  The settings.
     */
    public function __construct(AdminField ...$values)
    {
        $this->values = array_values($values);
    }

    /**
     * {@inheritDoc}
     */
    public function applyTo(AgentBuilder $agent): void
    {
        $agent->adminEditable(...$this->values);
    }
}
