<?php

declare(strict_types=1);

namespace Pollora\Adi;

use Closure;
use Pollora\Adi\Domain\Evaluation\Dataset;
use Pollora\Adi\Domain\Model\ModelPrice;
use Pollora\Adi\Domain\Run\Run;
use Pollora\Adi\Testing\AdiFake;
use Pollora\Adi\Testing\FakeResponse;
use Pollora\Adi\Testing\FakeUsageException;

/**
 * The way in for agents declared without a class.
 *
 * It holds the registry of the current request, which classes found by discovery
 * join too, and in a test the fake that stands for the site.
 */
final class Adi
{
    private static ?AgentRegistry $agents = null;

    private static ?MissionRegistry $missions = null;

    private static ?EvaluationRegistry $evaluations = null;

    private static ?AdiFake $fake = null;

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
     * The reference cases of an agent, to chain `case()` on. Measured with `wp adi eval`.
     */
    public static function evaluation(string $agent, string $dataset = 'default'): Dataset
    {
        return self::evaluations()->dataset($agent, $dataset);
    }

    /**
     * Every dataset declared so far.
     */
    public static function evaluations(): EvaluationRegistry
    {
        return self::$evaluations ??= new EvaluationRegistry;
    }

    /**
     * Declare a mission: steps carried out by several agents. The same id twice is an error.
     */
    public static function mission(string $id): MissionBuilder
    {
        $builder = new MissionBuilder($id);

        self::missions()->add($builder);

        return $builder;
    }

    /**
     * Every mission declared so far.
     */
    public static function missions(): MissionRegistry
    {
        return self::$missions ??= new MissionRegistry;
    }

    /**
     * Use another registry, such as one bound in a container. Null starts afresh, for tests.
     */
    public static function useRegistry(?AgentRegistry $registry): void
    {
        self::$agents = $registry;

        if (! $registry instanceof AgentRegistry) {
            self::$missions = null;
            self::$evaluations = null;
        }

        self::$fake = null;
    }

    /**
     * For tests: run the declared agents on responses written in advance, with no
     * model called, no ability run and nothing stored. Each call starts afresh.
     *
     * Only Adi::run() goes through it: a StartRun or a RunScheduler your code wires
     * keeps its own adapters.
     *
     * @param  list<FakeResponse>  $responses  One for each call the model will get, in order.
     * @param  ModelPrice|null  $price  Price of the fake model: 3 in and 15 out per million tokens by default.
     */
    public static function fake(array $responses = [], ?ModelPrice $price = null): AdiFake
    {
        return self::$fake = new AdiFake(self::agents(), $responses, $price);
    }

    /**
     * See AdiFake::run(). Only after fake().
     *
     * @param  array<array-key, mixed>  $inputs
     *
     * @throws FakeUsageException
     */
    public static function run(string $agent, array $inputs = [], ?int $initiatedBy = null): Run
    {
        return self::faking()->run($agent, $inputs, $initiatedBy);
    }

    /**
     * See AdiFake::assertAbilityCalled().
     *
     * @param  (Closure(array<string, mixed>): bool)|null  $with
     */
    public static function assertAbilityCalled(string $ability, ?Closure $with = null): void
    {
        self::faking()->assertAbilityCalled($ability, $with);
    }

    /** See AdiFake::assertAbilityNotCalled(). */
    public static function assertAbilityNotCalled(string $ability): void
    {
        self::faking()->assertAbilityNotCalled($ability);
    }

    /** See AdiFake::assertRequestedApproval(). */
    public static function assertRequestedApproval(string $agent, ?string $ability = null): void
    {
        self::faking()->assertRequestedApproval($agent, $ability);
    }

    /** See AdiFake::assertNothingWritten(). */
    public static function assertNothingWritten(): void
    {
        self::faking()->assertNothingWritten();
    }

    /** See AdiFake::assertBudgetReserved(). */
    public static function assertBudgetReserved(float $lessThan): void
    {
        self::faking()->assertBudgetReserved($lessThan);
    }

    private static function faking(): AdiFake
    {
        return self::$fake ?? throw FakeUsageException::notFaking();
    }
}
