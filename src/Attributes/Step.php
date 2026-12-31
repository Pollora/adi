<?php

declare(strict_types=1);

namespace Pollora\Adi\Attributes;

use Attribute;

/**
 * A step an agent carries out. The method is given the results of the steps before,
 * by id, and returns what the agent works on.
 */
#[Attribute(Attribute::TARGET_METHOD)]
final readonly class Step
{
    /**
     * @param  list<string>  $after
     */
    public function __construct(public string $agent, public array $after = [], public string $label = '') {}
}
