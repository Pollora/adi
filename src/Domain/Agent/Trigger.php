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
     *
     * @throws InvalidAgentDefinitionException When a trigger that needs a name has none.
     */
    private function __construct(public TriggerType $type, public string $name)
    {
        if ($type !== TriggerType::Manual && trim($name) === '') {
            throw InvalidAgentDefinitionException::unnamedTrigger($type);
        }
    }

    /**
     * Start when a WordPress action fires.
     *
     * @throws InvalidAgentDefinitionException When the name is empty.
     */
    public static function action(string $hook): self
    {
        return new self(TriggerType::Action, $hook);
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
}
