<?php

declare(strict_types=1);

namespace Pollora\Adi\Attributes;

use Attribute;

/**
 * Marks a class as an agent and names it. The class extends BaseAgent.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final readonly class Agent
{
    /**
     * @param  string  $id  Lowercase words separated by dashes, unique on the site.
     * @param  string  $label  Name shown to people; the id when left empty.
     */
    public function __construct(public string $id, public string $label = '') {}
}
