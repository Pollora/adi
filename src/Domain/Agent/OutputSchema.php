<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Agent;

use BackedEnum;
use JsonException;
use Pollora\Adi\Attributes\ListOf;
use Pollora\Adi\Domain\Exception\InvalidAgentDefinitionException;
use ReflectionClass;
use ReflectionEnum;
use ReflectionNamedType;
use ReflectionProperty;
use stdClass;

/**
 * The shape of a structured answer, read from the public properties of a class.
 *
 * The same shape asks the model for its answer and checks what it gave: a provider
 * that ignores the schema does not get its answer accepted. Every property is
 * required and nothing else is allowed, as the strict modes of providers expect;
 * a value that may be missing is a nullable property.
 */
final readonly class OutputSchema
{
    private const array SCALARS = ['string' => 'string', 'int' => 'integer', 'float' => 'number', 'bool' => 'boolean'];

    /**
     * @param  array<string, mixed>  $schema  JSON Schema of the answer.
     */
    private function __construct(public array $schema) {}

    /**
     * @param  class-string  $class
     *
     * @throws InvalidAgentDefinitionException When a property cannot be described.
     */
    public static function of(string $class): self
    {
        return new self(self::object($class, []));
    }

    /**
     * Where an answer first differs from the shape, or null when it fits.
     *
     * The place is made of property names and list positions only: nothing the model
     * wrote is repeated.
     */
    public function mismatch(string $answer): ?string
    {
        try {
            $value = json_decode($answer, false, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return 'it is not JSON';
        }

        return $this->compare($value, $this->schema, 'the answer');
    }

    /**
     * @param  array<string, mixed>  $schema
     */
    private function compare(mixed $value, array $schema, string $place): ?string
    {
        $types = (array) $schema['type'];

        if ($value === null) {
            return in_array('null', $types, true) ? null : "{$place} is null";
        }

        $fits = match ($types[0]) {
            'string' => is_string($value),
            'integer' => is_int($value),
            'number' => is_int($value) || is_float($value),
            'boolean' => is_bool($value),
            'array' => is_array($value),
            default => $value instanceof stdClass,
        };

        if (! $fits) {
            return "{$place} is not of type {$types[0]}";
        }

        if (isset($schema['enum']) && ! in_array($value, $schema['enum'], true)) {
            return "{$place} is not one of the accepted values";
        }

        if (is_array($value)) {
            foreach (array_values($value) as $index => $item) {
                if (($mismatch = $this->compare($item, $schema['items'], "{$place}[{$index}]")) !== null) {
                    return $mismatch;
                }
            }
        }

        return $value instanceof stdClass ? $this->compareProperties((array) $value, $schema['properties'], $place) : null;
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @param  array<string, array<string, mixed>>  $properties
     */
    private function compareProperties(array $values, array $properties, string $place): ?string
    {
        if (array_diff_key($values, $properties) !== []) {
            return "{$place} has a property that was not asked for";
        }

        foreach ($properties as $name => $property) {
            if (! array_key_exists($name, $values)) {
                return "{$place}.{$name} is missing";
            }

            if (($mismatch = $this->compare($values[$name], $property, "{$place}.{$name}")) !== null) {
                return $mismatch;
            }
        }

        return null;
    }

    /**
     * @param  class-string  $class
     * @param  list<string>  $within  Classes being described, to stop at a class that holds itself.
     * @return array<string, mixed>
     */
    private static function object(string $class, array $within): array
    {
        if (in_array($class, $within, true)) {
            throw InvalidAgentDefinitionException::unsupportedOutput($class, 'holds itself');
        }

        $properties = [];

        foreach ((new ReflectionClass($class))->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
            if (! $property->isStatic()) {
                $properties[$property->getName()] = self::property($property, [...$within, $class]);
            }
        }

        if ($properties === []) {
            throw InvalidAgentDefinitionException::unsupportedOutput($class, 'has no public property');
        }

        return [
            'type' => 'object',
            'properties' => $properties,
            'required' => array_keys($properties),
            'additionalProperties' => false,
        ];
    }

    /**
     * @param  list<string>  $within
     * @return array<string, mixed>
     */
    private static function property(ReflectionProperty $property, array $within): array
    {
        $place = $property->class.'::$'.$property->getName();
        $type = $property->getType();

        if (! $type instanceof ReflectionNamedType) {
            throw InvalidAgentDefinitionException::unsupportedOutput($place, 'needs one type, not a union or none');
        }

        $name = $type->getName() === 'self' ? $property->class : $type->getName();
        $items = $property->getAttributes(ListOf::class);

        if (($name === 'array') !== ($items !== [])) {
            throw InvalidAgentDefinitionException::unsupportedOutput($place, 'is a list: an array takes #[ListOf], and only an array does');
        }

        $schema = $name === 'array'
            ? ['type' => 'array', 'items' => self::value($items[0]->newInstance()->type, $place, $within)]
            : self::value($name, $place, $within);

        if ($type->allowsNull()) {
            $schema['type'] = [$schema['type'], 'null'];

            if (isset($schema['enum'])) {
                $schema['enum'][] = null;
            }
        }

        return $schema;
    }

    /**
     * @param  list<string>  $within
     * @return array<string, mixed>
     */
    private static function value(string $type, string $place, array $within): array
    {
        if (isset(self::SCALARS[$type])) {
            return ['type' => self::SCALARS[$type]];
        }

        if (is_subclass_of($type, BackedEnum::class)) {
            return [
                'type' => self::SCALARS[(string) (new ReflectionEnum($type))->getBackingType()],
                'enum' => array_map(static fn (BackedEnum $case): int|string => $case->value, $type::cases()),
            ];
        }

        // An interface, a pure enum or a class of PHP itself says nothing a model could fill in.
        if (! class_exists($type) || enum_exists($type) || (new ReflectionClass($type))->isInternal()) {
            throw InvalidAgentDefinitionException::unsupportedOutput($place, sprintf('has the type "%s", which cannot be described', $type));
        }

        return self::object($type, $within);
    }
}
