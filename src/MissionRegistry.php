<?php

declare(strict_types=1);

namespace Pollora\Adi;

use Closure;
use Pollora\Adi\Attributes\Checkpoint;
use Pollora\Adi\Attributes\Mission;
use Pollora\Adi\Attributes\Step;
use Pollora\Adi\Domain\Exception\InvalidMissionException;
use Pollora\Adi\Domain\Mission\MissionDefinition;
use ReflectionClass;
use ReflectionMethod;
use Throwable;

/**
 * The missions declared by code.
 */
final class MissionRegistry
{
    /** @var list<MissionBuilder> */
    private array $builders = [];

    /** @var list<class-string> */
    private array $classes = [];

    /** @var array<string, MissionDefinition>|null */
    private ?array $built = null;

    /** @var list<string> */
    private array $problems = [];

    /** @var Closure(class-string): object */
    private readonly Closure $make;

    /**
     * @param  (Closure(class-string): object)|null  $make  Creates a mission from its class, for instance through a container.
     */
    public function __construct(?Closure $make = null)
    {
        $this->make = $make ?? static fn (string $class): object => new $class;
    }

    public function add(MissionBuilder $mission): void
    {
        $this->builders[] = $mission;
        $this->built = null;
    }

    /**
     * @param  class-string  $class  Marked #[Mission].
     */
    public function addClass(string $class): void
    {
        $this->classes[] = $class;
        $this->built = null;
    }

    /**
     * The missions that are declared right. One that is not is left out, and said by
     * problems(): the others still work, those at work included.
     *
     * @return array<string, MissionDefinition> By id.
     */
    public function all(): array
    {
        if ($this->built !== null) {
            return $this->built;
        }

        $this->built = [];
        $this->problems = [];

        foreach ($this->builders as $builder) {
            $this->keep($builder->build(...));
        }

        foreach ($this->classes as $class) {
            $this->keep(fn (): MissionDefinition => $this->read($class));
        }

        return $this->built ?? [];
    }

    /**
     * @return list<string> Why missions were left out.
     */
    public function problems(): array
    {
        $this->all();

        return $this->problems;
    }

    public function get(string $id): ?MissionDefinition
    {
        return $this->all()[$id] ?? null;
    }

    /**
     * @param  Closure(): MissionDefinition  $declare
     */
    private function keep(Closure $declare): void
    {
        try {
            $mission = $declare();

            if (isset($this->built[$mission->id])) {
                throw InvalidMissionException::duplicate($mission->id);
            }

            $this->built[$mission->id] = $mission;
        } catch (Throwable $error) {
            $this->problems[] = $error->getMessage();
            error_log('adi: a mission is left out: '.$error->getMessage());
        }
    }

    /**
     * @param  class-string  $class
     */
    private function read(string $class): MissionDefinition
    {
        $reflection = new ReflectionClass($class);
        $mission = ($reflection->getAttributes(Mission::class)[0] ?? throw InvalidMissionException::notDeclared($class))->newInstance();
        $builder = (new MissionBuilder($mission->id))->label($mission->label);
        $instance = ($this->make)($class);

        foreach ($reflection->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            $id = strtolower((string) preg_replace('/(?<=[a-z0-9])(?=[A-Z])/', '-', $method->getName()));

            foreach ($method->getAttributes(Step::class) as $attribute) {
                $step = $attribute->newInstance();
                $builder->step($id, $step->agent, $step->after, static fn (array $results): array => (array) $method->invoke($instance, $results), $step->label);
            }

            foreach ($method->getAttributes(Checkpoint::class) as $attribute) {
                $checkpoint = $attribute->newInstance();
                $builder->checkpoint($id, $checkpoint->question, $checkpoint->after, $checkpoint->label);
            }
        }

        return $builder->build();
    }
}
