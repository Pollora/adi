<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Agent;

use Pollora\Adi\Domain\Exception\InvalidAgentDefinitionException;

/**
 * One way an agent is started: a hook, a schedule, a command, a person or a mission.
 */
final readonly class Trigger
{
    /**
     * @param  string  $name  Hook, schedule or command name; empty for a manual trigger.
     * @param  string  $when  For an action, the value its first argument must have; empty for any.
     *
     * @throws InvalidAgentDefinitionException When a trigger that needs a name has none.
     */
    private function __construct(public TriggerType $type, public string $name, public string $when = '')
    {
        if ($type !== TriggerType::Manual && trim($name) === '') {
            throw InvalidAgentDefinitionException::unnamedTrigger($type);
        }
    }

    /**
     * Start when a WordPress action fires.
     *
     * @param  string  $when  Start only when the first argument is this, such as `publish` for
     *                        `transition_post_status`. Empty for any.
     *
     * @throws InvalidAgentDefinitionException When the name is empty.
     */
    public static function action(string $hook, string $when = ''): self
    {
        return new self(TriggerType::Action, $hook, $when);
    }

    /**
     * Start on a recurrence, such as `daily`.
     *
     * @throws InvalidAgentDefinitionException When the name is empty.
     */
    public static function schedule(string $recurrence): self
    {
        return new self(TriggerType::Schedule, $recurrence);
    }

    /**
     * Start from the command line.
     *
     * @throws InvalidAgentDefinitionException When the name is empty.
     */
    public static function command(string $name): self
    {
        return new self(TriggerType::Command, $name);
    }

    /**
     * Start when a person asks for it.
     */
    public static function manual(): self
    {
        return new self(TriggerType::Manual, '');
    }

    /**
     * Start as a step of a mission that involves several agents.
     *
     * @throws InvalidAgentDefinitionException When the name is empty.
     */
    public static function mission(string $mission): self
    {
        return new self(TriggerType::Mission, $mission);
    }

    /**
     * Start as a case of a reference dataset.
     *
     * @throws InvalidAgentDefinitionException When the name is empty.
     */
    public static function evaluation(string $dataset): self
    {
        return new self(TriggerType::Evaluation, $dataset);
    }
}
