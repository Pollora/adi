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
     */
    private function __construct(public TriggerType $type, public string $name)
    {
        if ($type !== TriggerType::Manual && trim($name) === '') {
            throw InvalidAgentDefinitionException::unnamedTrigger($type);
        }
    }

    public static function action(string $hook): self
    {
        return new self(TriggerType::Action, $hook);
    }

    public static function schedule(string $recurrence): self
    {
        return new self(TriggerType::Schedule, $recurrence);
    }

    public static function command(string $name): self
    {
        return new self(TriggerType::Command, $name);
    }

    public static function manual(): self
    {
        return new self(TriggerType::Manual, '');
    }

    public static function mission(string $mission): self
    {
        return new self(TriggerType::Mission, $mission);
    }
}
