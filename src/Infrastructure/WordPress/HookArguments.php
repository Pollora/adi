<?php

declare(strict_types=1);

namespace Pollora\Adi\Infrastructure\WordPress;

use WP_Comment;
use WP_Post;
use WP_Term;
use WP_User;

/**
 * What a run is told of the arguments of a hook.
 *
 * A trigger says what happened; what it happened to is read by an ability, which
 * checks rights. Only numbers, booleans, short identifiers and the type and id of
 * WordPress objects are kept, so that no password, hash, address or content of a
 * hook reaches the model or the tables of adi.
 *
 * @internal
 */
final class HookArguments
{
    /** A status, a slug, a meta key: no space and no `@`. */
    private const string IDENTIFIER = '/^[A-Za-z0-9_\-.:\/]{1,64}\z/';

    /**
     * @param  array<array-key, mixed>  $arguments
     * @return list<mixed>
     */
    public static function capture(array $arguments): array
    {
        return array_values(array_map(self::one(...), $arguments));
    }

    /**
     * What the hook is about, such as `post:42`: its first WordPress object, or nothing.
     *
     * @param  array<array-key, mixed>  $arguments
     */
    public static function object(array $arguments): string
    {
        foreach ($arguments as $argument) {
            $reference = self::reference($argument);

            if ($reference !== null) {
                return $reference['type'].':'.$reference['id'];
            }
        }

        return '';
    }

    private static function one(mixed $argument): mixed
    {
        return match (true) {
            is_int($argument), is_bool($argument), $argument === null => $argument,
            is_float($argument) => is_finite($argument) ? $argument : null,
            is_string($argument) => preg_match(self::IDENTIFIER, $argument) === 1 ? $argument : ['type' => 'text'],
            is_array($argument) => ['type' => 'list'],
            default => self::reference($argument) ?? ['type' => 'object'],
        };
    }

    /**
     * @return array{type: string, id: int}|null
     */
    private static function reference(mixed $argument): ?array
    {
        return match (true) {
            $argument instanceof WP_Post => ['type' => 'post', 'id' => (int) $argument->ID],
            $argument instanceof WP_User => ['type' => 'user', 'id' => (int) $argument->ID],
            $argument instanceof WP_Term => ['type' => 'term', 'id' => (int) $argument->term_id],
            $argument instanceof WP_Comment => ['type' => 'comment', 'id' => (int) $argument->comment_ID],
            default => null,
        };
    }
}
