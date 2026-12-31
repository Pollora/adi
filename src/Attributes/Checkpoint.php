<?php

declare(strict_types=1);

namespace Pollora\Adi\Attributes;

use Attribute;

/**
 * A step where a person says whether the mission goes on. The method is not called.
 */
#[Attribute(Attribute::TARGET_METHOD)]
final readonly class Checkpoint
{
    /**
     * @param  list<string>  $after
     */
    public function __construct(public string $question, public array $after = [], public string $label = '') {}
}
