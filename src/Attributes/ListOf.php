<?php

declare(strict_types=1);

namespace Pollora\Adi\Attributes;

use Attribute;

/**
 * What a list of a structured answer holds: PHP has no type for it.
 *
 *     #[ListOf('string')]
 *     public array $keywords;
 */
#[Attribute(Attribute::TARGET_PROPERTY)]
final readonly class ListOf
{
    /**
     * @param  string  $type  `string`, `int`, `float`, `bool`, or the class of an enum or of an object.
     */
    public function __construct(public string $type) {}
}
