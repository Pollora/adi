<?php

declare(strict_types=1);

namespace Pollora\Adi;

/**
 * The way in for agents declared without a class.
 *
 * It holds nothing but the registry of the current request, which classes found
 * by discovery join too.
 */
final class Adi
{
    private static ?AgentRegistry $agents = null;

    /**
     * Declare an agent. Each call adds one: the same id twice is an error.
     *
     * @param  string  $id  Lowercase words separated by dashes, unique on the site.
     */
    public static function agent(string $id): AgentBuilder
    {
        $builder = new AgentBuilder($id);

        self::agents()->add($builder);

        return $builder;
    }

    /**
     * Every agent declared so far.
     */
    public static function agents(): AgentRegistry
    {
        return self::$agents ??= new AgentRegistry;
    }

    /**
     * Use another registry, such as one bound in a container. Null starts afresh, for tests.
     */
    public static function useRegistry(?AgentRegistry $registry): void
    {
        self::$agents = $registry;
    }
}
