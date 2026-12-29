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
 * checks rights. Nothing tells a password or a key from any other string, so no
 * string is kept unless the site itself defines it: the name of a post status, a
 * post type or a taxonomy, or the value the trigger waits for. Numbers, booleans
 * and the type and id of WordPress objects are kept too.
 *
 * @internal
 */
final class HookArguments
{
    /**
     * @param  array<array-key, mixed>  $arguments
     * @param  string  $expected  A value the agent declared, so already known to it.
     * @return list<mixed>
     */
    public static function capture(array $arguments, string $expected = ''): array
    {
        return array_values(array_map(static fn (mixed $argument): mixed => self::one($argument, $expected), $arguments));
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

    private static function one(mixed $argument, string $expected): mixed
    {
        return match (true) {
            is_int($argument), is_bool($argument), $argument === null => $argument,
            is_float($argument) => is_finite($argument) ? $argument : null,
            is_string($argument) => self::isDefined($argument, $expected) ? $argument : ['type' => 'text'],
            is_array($argument) => ['type' => 'list'],
            default => self::reference($argument) ?? ['type' => 'object'],
        };
    }

    private static function isDefined(string $argument, string $expected): bool
    {
        return ($expected !== '' && $argument === $expected)
            || get_post_status_object($argument) !== null
            || post_type_exists($argument)
            || taxonomy_exists($argument);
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
