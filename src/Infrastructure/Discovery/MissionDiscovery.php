<?php

declare(strict_types=1);

namespace Pollora\Adi\Infrastructure\Discovery;

use Pollora\Adi\Attributes\Mission;
use Pollora\Adi\MissionRegistry;
use Pollora\Discovery\Domain\Contracts\DiscoveryInterface;
use Pollora\Discovery\Domain\Contracts\DiscoveryLocationInterface;
use Pollora\Discovery\Domain\Contracts\ReflectionCacheInterface;
use Pollora\Discovery\Domain\Services\IsDiscovery;
use Spatie\StructureDiscoverer\Data\DiscoveredClass;
use Spatie\StructureDiscoverer\Data\DiscoveredStructure;

/**
 * Finds the classes marked with `#[Mission]` and hands them to the registry.
 *
 * It decides from the scan alone, which discovery caches, and never loads the
 * class: once the cache is warm, no file is read until a mission is needed.
 */
final class MissionDiscovery implements DiscoveryInterface
{
    use IsDiscovery;

    /**
     * @param  MissionRegistry  $missions  Where the classes go.
     */
    public function __construct(private readonly MissionRegistry $missions) {}

    /**
     * Keep the class when it carries the attribute. An abstract class is a base for missions, not one.
     */
    public function discover(DiscoveryLocationInterface $location, DiscoveredStructure $structure, ?ReflectionCacheInterface $reflectionCache = null): void
    {
        if (! $structure instanceof DiscoveredClass || $structure->isAbstract) {
            return;
        }

        foreach ($structure->attributes as $attribute) {
            if (ltrim($attribute->class, '\\') === Mission::class) {
                $this->getItems()->add($location, ltrim($structure->namespace.'\\'.$structure->name, '\\'));

                return;
            }
        }
    }

    /**
     * Declare the classes that were found.
     */
    public function apply(): void
    {
        foreach ($this->getItems() as $class) {
            /** @var class-string $class */
            $this->missions->addClass($class);
        }
    }
}
