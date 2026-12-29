<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Run;

use JsonException;
use Pollora\Adi\Domain\Agent\Trigger;
use Pollora\Adi\Domain\Exception\InvalidRunInputException;

/**
 * Identifies the work a trigger asks for, so that a hook fired twice starts one run.
 */
final readonly class IdempotencyKey
{
    /**
     * Built from the work with for(), or read back with fromString().
     */
    private function __construct(public string $value) {}

    /**
     * @param  string  $object  What the work is about, such as `post:42`; empty when nothing in particular.
     * @param  array<array-key, mixed>  $inputs  Order of the keys does not matter, order of a list does.
     * @param  string  $occurrence  Tells apart two legitimate runs that are otherwise identical. A
     *                              schedule passes its due date, or its second run would be a duplicate.
     * @param  bool  $dryRun  A simulation is other work than the real run, which it must not block.
     *
     * @throws InvalidRunInputException When the inputs cannot be written as JSON.
     */
    public static function for(string $agentId, Trigger $trigger, string $object = '', array $inputs = [], string $occurrence = '', bool $dryRun = false): self
    {
        try {
            $payload = json_encode(
                [$agentId, $trigger->type->value, $trigger->name, $object, self::sorted($inputs), $occurrence, ...($dryRun ? ['dry_run'] : [])],
                JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION,
            );
        } catch (JsonException $exception) {
            throw InvalidRunInputException::notSerialisable($agentId, $exception);
        }

        return new self(hash('sha256', $payload));
    }

    /**
     * A key read back from storage.
     *
     * @throws InvalidRunInputException When the value is not a key.
     */
    public static function fromString(string $value): self
    {
        if (preg_match('/^[a-f0-9]{64}\z/', $value) !== 1) {
            throw InvalidRunInputException::malformedKey($value);
        }

        return new self($value);
    }

    /**
     * Whether both keys stand for the same work.
     */
    public function equals(self $other): bool
    {
        return $this->value === $other->value;
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return array<array-key, mixed>
     */
    private static function sorted(array $values): array
    {
        if (! array_is_list($values)) {
            ksort($values);
        }

        return array_map(
            static fn (mixed $value): mixed => is_array($value) ? self::sorted($value) : $value,
            $values,
        );
    }
}
