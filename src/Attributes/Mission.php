<?php

declare(strict_types=1);

namespace Pollora\Adi\Attributes;

use Attribute;

/**
 * Makes a class a mission. Its methods marked #[Step] and #[Checkpoint] are its steps,
 * in the order written; the name of each, with dashes, is its id.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final readonly class Mission
{
    public function __construct(public string $id, public string $label = '') {}
}
