<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Agent;

use Pollora\Adi\Domain\Exception\InvalidAgentDefinitionException;
use Pollora\Adi\Domain\Money;

/**
 * What the admin changed on an agent declared in code. Null keeps what the code says.
 *
 * A setting only applies while the code lets the admin change it: locking it again
 * brings the declared value back.
 */
final readonly class AgentSettings
{
    /**
     * @param  string|null  $schedule  A WP-Cron recurrence that replaces the declared schedules, or an empty string for none.
     * @param  array{perRun: Money|null, perMonth: Money|null}|null  $budget  Both caps together, so that a value changed here never mixes with one changed in code.
     */
    public function __construct(
        public ?bool $enabled = null,
        public ?string $schedule = null,
        public ?array $budget = null,
        public ?ApprovalRequirement $approval = null,
    ) {}

    public function isEmpty(): bool
    {
        return $this->enabled === null && $this->schedule === null && $this->budget === null && ! $this->approval instanceof ApprovalRequirement;
    }

    /**
     * The same settings with one of them set, or given back to the code when null.
     *
     * @param  bool|string|array{perRun: Money|null, perMonth: Money|null}|ApprovalRequirement|null  $value
     *
     * @throws InvalidAgentDefinitionException When the value is not one of that setting.
     */
    public function with(AdminField $field, bool|string|array|ApprovalRequirement|null $value): self
    {
        $fits = $value === null || match ($field) {
            AdminField::Enabled => is_bool($value),
            AdminField::Schedule => is_string($value),
            AdminField::Budget => is_array($value),
            AdminField::Approval => $value instanceof ApprovalRequirement,
        };

        if (! $fits) {
            throw InvalidAgentDefinitionException::unfitSetting($field->value);
        }

        return new self(
            $field === AdminField::Enabled ? (is_bool($value) ? $value : null) : $this->enabled,
            $field === AdminField::Schedule ? (is_string($value) ? $value : null) : $this->schedule,
            $field === AdminField::Budget ? (is_array($value) ? $value : null) : $this->budget,
            $field === AdminField::Approval ? ($value instanceof ApprovalRequirement ? $value : null) : $this->approval,
        );
    }

    /**
     * The definition as the admin left it.
     *
     * @throws InvalidAgentDefinitionException When the agent could not run safely with these settings.
     */
    public function apply(AgentDefinition $agent): AgentDefinition
    {
        $budget = $agent->budget;
        $policy = $agent->policy;

        if ($this->budget !== null && $agent->isAdminEditable(AdminField::Budget)) {
            $budget = new AgentBudget($this->budget['perRun'], $this->budget['perMonth'], $budget->onExceed);
        }

        // Only how much is asked changes: what always asks a person is not a setting.
        if ($this->approval instanceof ApprovalRequirement && $agent->isAdminEditable(AdminField::Approval)) {
            $policy = new Policy($this->approval, $policy->approvalFor, $policy->securityMode, $policy->dryRun, $policy->limits);
        }

        return new AgentDefinition(
            id: $agent->id,
            instructions: $agent->instructions,
            abilities: $agent->abilities,
            label: $agent->label,
            profile: $agent->profile,
            budget: $budget,
            policy: $policy,
            triggers: $this->scheduled($agent->triggers, $agent->adminEditable),
            adminEditable: $agent->adminEditable,
            output: $agent->output,
            enabled: $this->switchesOff($agent->adminEditable) ? false : $agent->enabled,
            minutesSaved: $agent->minutesSaved,
        );
    }

    /**
     * Whether these settings switch off an agent that lets the admin do so.
     *
     * @param  list<AdminField>  $editable
     */
    public function switchesOff(array $editable): bool
    {
        return $this->enabled === false && in_array(AdminField::Enabled, $editable, true);
    }

    /**
     * What starts the agent: nothing when it is off.
     *
     * @param  list<Trigger>  $declared
     * @param  list<AdminField>  $editable
     * @return list<Trigger>
     */
    public function triggers(array $declared, array $editable): array
    {
        return $this->switchesOff($editable) ? [] : $this->scheduled($declared, $editable);
    }

    /**
     * The triggers as chosen, on or off: the chosen schedule in place of the declared
     * ones, the others as declared.
     *
     * @param  list<Trigger>  $declared
     * @param  list<AdminField>  $editable
     * @return list<Trigger>
     */
    public function scheduled(array $declared, array $editable): array
    {
        if ($this->schedule === null || ! in_array(AdminField::Schedule, $editable, true)) {
            return $declared;
        }

        $triggers = array_values(array_filter($declared, static fn (Trigger $trigger): bool => $trigger->type !== TriggerType::Schedule));

        if ($this->schedule !== '') {
            $triggers[] = Trigger::schedule($this->schedule);
        }

        return $triggers;
    }
}
