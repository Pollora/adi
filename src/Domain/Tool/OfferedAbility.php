<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Tool;

/**
 * An ability the site lets agents created in the admin use.
 */
final readonly class OfferedAbility
{
    /**
     * @param  bool  $writes  Whether it changes something, and so waits for a person.
     * @param  list<string>  $capabilities  The rights the user of an agent needs to use it.
     */
    public function __construct(
        public string $name,
        public string $label,
        public string $description,
        public bool $writes,
        public array $capabilities,
    ) {}
}
