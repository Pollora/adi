<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Change;

/**
 * What one call would change on one object, limited to the fields it touches.
 */
final readonly class Change
{
    /**
     * @param  string  $type  Kind of object, such as `post` or `term`.
     * @param  string|null  $objectId  Null for an object the call creates.
     * @param  array<array-key, mixed>|null  $before  Null for an object that does not exist yet.
     * @param  array<array-key, mixed>|null  $after  Null for an object the call removes.
     * @param  bool  $reversible  Whether writing $before back undoes this.
     */
    public function __construct(
        public string $type,
        public ?string $objectId,
        public ?array $before,
        public ?array $after,
        public bool $reversible = true,
    ) {}

    /**
     * The same for the same values, whatever the order of their keys: tells whether an
     * object changed since it was read.
     *
     * @param  array<array-key, mixed>|null  $state
     */
    public static function fingerprint(?array $state): string
    {
        return hash('sha256', json_encode(
            $state === null ? null : self::sorted($state),
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE,
        ));
    }

    /**
     * @param  array<array-key, mixed>  $state
     * @return array<array-key, mixed>
     */
    private static function sorted(array $state): array
    {
        // A list keeps its order, which may carry a meaning, such as that of menu items.
        if (! array_is_list($state)) {
            ksort($state);
        }

        return array_map(static fn (mixed $value): mixed => is_array($value) ? self::sorted($value) : $value, $state);
    }
}
