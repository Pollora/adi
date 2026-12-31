<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Exception;

use InvalidArgumentException;
use Pollora\Adi\Domain\Agent\TriggerType;

/**
 * Thrown when an agent is declared in a way adi cannot run safely.
 */
final class InvalidAgentDefinitionException extends InvalidArgumentException
{
    /**
     * The id is used in hooks, commands and storage, so its format is strict.
     */
    public static function malformedId(string $id): self
    {
        return new self(sprintf('Agent id "%s" is malformed: use lowercase words separated by dashes, such as "seo-writer".', $id));
    }

    /**
     * An agent without instructions would run on the model's own idea of the task.
     */
    public static function incompleteAuthored(string $id): self
    {
        return new self(sprintf('Agent "%s" needs a name, a job and at least one ability.', $id));
    }

    public static function unreadableAgent(string $id): self
    {
        return new self(sprintf('What was kept of agent "%s" cannot be read or written.', $id));
    }

    public static function missingInstructions(string $id): self
    {
        return new self(sprintf('Agent "%s" has no instructions.', $id));
    }

    /**
     * The name does not have the `namespace/slug` form of a WordPress ability.
     */
    public static function malformedAbility(string $id, string $ability): self
    {
        return new self(sprintf('Agent "%s" uses "%s", which is not an ability name: expected "namespace/slug".', $id, $ability));
    }

    /**
     * Most likely a typo, which would leave the intended ability unguarded.
     */
    public static function approvalForUnusedAbility(string $id, string $ability): self
    {
        return new self(sprintf('Agent "%s" asks approval for "%s", which is not among the abilities it uses.', $id, $ability));
    }

    /**
     * The attribute was put on a class that cannot describe an agent.
     */
    public static function notAnAgentClass(string $class, string $base): self
    {
        return new self(sprintf('%s is declared as an agent but does not extend %s.', $class, $base));
    }

    /**
     * Without the attribute, the agent has no id.
     */
    public static function missingAgentAttribute(string $class): self
    {
        return new self(sprintf('%s has no #[Agent] attribute.', $class));
    }

    /**
     * The answer of the model could not be given a shape.
     */
    public static function unknownOutputClass(string $id, string $class): self
    {
        return new self(sprintf('Agent "%s" answers with the class "%s", which does not exist.', $id, $class));
    }

    /**
     * A structured answer is made of scalars, backed enums, objects and typed lists.
     */
    public static function unsupportedOutput(string $place, string $why): self
    {
        return new self(sprintf('%s cannot describe an answer: it %s.', $place, $why));
    }

    /**
     * Every trigger but the manual one points at a hook, a schedule, a command or a mission.
     */
    public static function unnamedTrigger(TriggerType $type): self
    {
        return new self(sprintf('A trigger of type "%s" needs a name.', $type->value));
    }

    /**
     * The monthly cap would always stop the run first.
     */
    public static function runBudgetAboveMonth(): self
    {
        return new self('The budget of one run cannot be higher than the budget of the month.');
    }

    /**
     * A cap of zero would mean either "never run" or "no cap", so it is refused.
     */
    public static function limitBelowOne(string $name, int $value): self
    {
        return new self(sprintf('The limit "%s" must be at least 1, %d given.', $name, $value));
    }

    /**
     * Zero means no requirement; below it, the value has no meaning.
     */
    public static function givenOwnAbility(string $agentId, string $ability): self
    {
        return new self(sprintf('Agent "%s" cannot be given "%s": an agent does not start or stop agents.', $agentId, $ability));
    }

    public static function noTimeSaved(string $agentId): self
    {
        return new self(sprintf('Agent "%s": the time saved by a job is at least one minute.', $agentId));
    }

    public static function negativeLimit(string $name, int $value): self
    {
        return new self(sprintf('"%s" cannot be negative, %d given.', $name, $value));
    }

    /**
     * Settings the admin saved, that can no longer be read or kept.
     */
    public static function unreadableSettings(string $id): self
    {
        return new self(sprintf('The settings of agent "%s" cannot be read or saved.', $id));
    }

    /**
     * A change to a setting that the code keeps to itself.
     */
    public static function lockedSetting(string $id, string $field): self
    {
        return new self(sprintf('Agent "%s" does not let its "%s" be changed here.', $id, $field));
    }

    /**
     * A value that is not of the kind its setting takes.
     */
    public static function unfitSetting(string $field): self
    {
        return new self(sprintf('This is not a value of the "%s" setting.', $field));
    }
}
