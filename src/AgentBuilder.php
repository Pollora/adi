<?php

declare(strict_types=1);

namespace Pollora\Adi;

use Closure;
use Pollora\Adi\Domain\Agent\AdminField;
use Pollora\Adi\Domain\Agent\AgentBudget;
use Pollora\Adi\Domain\Agent\AgentDefinition;
use Pollora\Adi\Domain\Agent\ApprovalRequirement;
use Pollora\Adi\Domain\Agent\DataSensitivity;
use Pollora\Adi\Domain\Agent\ModelTier;
use Pollora\Adi\Domain\Agent\OnExceed;
use Pollora\Adi\Domain\Agent\Policy;
use Pollora\Adi\Domain\Agent\RunLimits;
use Pollora\Adi\Domain\Agent\SecurityMode;
use Pollora\Adi\Domain\Agent\TaskProfile;
use Pollora\Adi\Domain\Agent\Trigger;
use Pollora\Adi\Domain\Exception\InvalidAgentDefinitionException;
use Pollora\Adi\Domain\Money;

/**
 * Describes an agent step by step.
 *
 * Attributes go through this builder too, so both ways of declaring an agent
 * end in the same definition. Lists add up when a method is called again, and an
 * argument left out keeps what was said before: a class can fix most of its
 * settings with attributes and complete them in `configure()`.
 */
final class AgentBuilder
{
    private string $label = '';

    /** @var string|(Closure(): string) */
    private string|Closure $instructions = '';

    /** @var list<string> */
    private array $abilities = [];

    private TaskProfile $profile;

    private AgentBudget $budget;

    private RunLimits $limits;

    private SecurityMode $securityMode = SecurityMode::Standard;

    private ApprovalRequirement $approval = ApprovalRequirement::Minimum;

    /** @var list<string> */
    private array $approvalFor = [];

    private bool $dryRun = false;

    /** @var list<Trigger> */
    private array $triggers = [];

    /** @var list<AdminField> */
    private array $adminEditable = [];

    /** @var class-string|null */
    private ?string $output = null;

    private ?int $minutesSaved = null;

    /**
     * @param  string  $id  Lowercase words separated by dashes, unique on the site.
     */
    public function __construct(public readonly string $id)
    {
        $this->profile = new TaskProfile;
        $this->budget = new AgentBudget;
        $this->limits = new RunLimits;
    }

    /**
     * The name shown to people. The id is used when there is none.
     */
    public function label(string $label): self
    {
        $this->label = $label;

        return $this;
    }

    /**
     * What the agent is asked to do.
     *
     * @param  string|(Closure(): string)  $instructions  A closure is called each time the agent is
     *                                                    read, so it may render a view or read an option.
     */
    public function instructions(string|Closure $instructions): self
    {
        $this->instructions = $instructions;

        return $this;
    }

    /**
     * Give the agent abilities. It may call no other.
     *
     * @param  string  ...$abilities  Full ability names, `namespace/slug`.
     */
    public function uses(string ...$abilities): self
    {
        $this->abilities = $this->merge($this->abilities, $abilities);

        return $this;
    }

    /**
     * Say what the task needs from a model. No model is named here: the site routes.
     *
     * @throws InvalidAgentDefinitionException When the context size is negative.
     */
    public function profile(
        ?ModelTier $tier = null,
        ?DataSensitivity $sensitivity = null,
        ?bool $vision = null,
        ?int $minContextTokens = null,
        ?bool $interactive = null,
    ): self {
        $this->profile = new TaskProfile(
            $tier ?? $this->profile->tier,
            $sensitivity ?? $this->profile->sensitivity,
            $vision ?? $this->profile->vision,
            $minContextTokens ?? $this->profile->minContextTokens,
            $interactive ?? $this->profile->interactive,
        );

        return $this;
    }

    /**
     * Cap what the agent may spend, in the site's budget currency.
     *
     * @throws InvalidAgentDefinitionException When one run may spend more than the month.
     */
    public function budget(
        Money|float|int|null $perRun = null,
        Money|float|int|null $perMonth = null,
        ?OnExceed $onExceed = null,
    ): self {
        $this->budget = new AgentBudget(
            $this->money($perRun) ?? $this->budget->perRun,
            $this->money($perMonth) ?? $this->budget->perMonth,
            $onExceed ?? $this->budget->onExceed,
        );

        return $this;
    }

    /**
     * Cap the length of a run, and how many runs of this agent go on at the same time.
     *
     * @throws InvalidAgentDefinitionException When a limit is below 1.
     */
    public function limits(?int $maxSteps = null, ?int $maxSeconds = null, ?int $maxContextTokens = null, ?int $maxConcurrentRuns = null): self
    {
        $this->limits = new RunLimits(
            $maxSteps ?? $this->limits->maxSteps,
            $maxSeconds ?? $this->limits->maxSeconds,
            $maxContextTokens ?? $this->limits->maxContextTokens,
            $maxConcurrentRuns ?? $this->limits->maxConcurrentRuns,
        );

        return $this;
    }

    /**
     * Choose how the agent is protected against instructions hidden in what it reads.
     */
    public function security(SecurityMode $mode): self
    {
        $this->securityMode = $mode;

        return $this;
    }

    /**
     * Wait for a human before every write, or before the given abilities only.
     *
     * Destructive abilities, and those that do not declare their effect, wait
     * for a human whether this is called or not.
     *
     * @param  string  ...$abilities  Among those the agent uses; none means every write.
     */
    public function requiresApproval(string ...$abilities): self
    {
        if ($abilities === []) {
            $this->approval = ApprovalRequirement::Writes;
        }

        $this->approvalFor = $this->merge($this->approvalFor, $abilities);

        return $this;
    }

    /**
     * Record what the agent would change instead of changing it.
     */
    public function dryRun(bool $dryRun = true): self
    {
        $this->dryRun = $dryRun;

        return $this;
    }

    /**
     * The minutes a person would have spent on one job, for reports. Your estimate.
     */
    public function timeSaved(int $minutes): self
    {
        $this->minutesSaved = $minutes;

        return $this;
    }

    /**
     * Start the agent on these triggers.
     */
    public function on(Trigger ...$triggers): self
    {
        $this->triggers = $this->merge($this->triggers, $triggers);

        return $this;
    }

    /**
     * What starts the agent, without building its definition: nothing is rendered.
     *
     * @return list<Trigger>
     */
    public function declaredTriggers(): array
    {
        return $this->triggers;
    }

    /**
     * What the admin may change, without rendering the instructions.
     *
     * @return list<AdminField>
     */
    public function declaredAdminEditable(): array
    {
        return $this->adminEditable;
    }

    /**
     * Expect a structured answer, described by the properties of a class.
     *
     * @param  class-string  $class
     *
     * @throws InvalidAgentDefinitionException When there is no such class.
     */
    public function output(string $class): self
    {
        if (! class_exists($class)) {
            throw InvalidAgentDefinitionException::unknownOutputClass($this->id, $class);
        }

        $this->output = $class;

        return $this;
    }

    /**
     * Let the admin change these settings. The others stay as declared.
     */
    public function adminEditable(AdminField ...$fields): self
    {
        $this->adminEditable = $this->merge($this->adminEditable, $fields);

        return $this;
    }

    /**
     * The definition as it stands now.
     *
     * @throws InvalidAgentDefinitionException When the agent could not run safely as declared.
     */
    public function build(): AgentDefinition
    {
        return new AgentDefinition(
            id: $this->id,
            instructions: is_string($this->instructions) ? $this->instructions : ($this->instructions)(),
            abilities: $this->abilities,
            label: $this->label,
            profile: $this->profile,
            budget: $this->budget,
            policy: new Policy($this->approval, $this->approvalFor, $this->securityMode, $this->dryRun, $this->limits),
            triggers: $this->triggers,
            adminEditable: $this->adminEditable,
            output: $this->output,
            minutesSaved: $this->minutesSaved,
        );
    }

    /**
     * An amount written by hand, or null when none was given.
     */
    private function money(Money|float|int|null $amount): ?Money
    {
        return $amount === null || $amount instanceof Money ? $amount : Money::of($amount);
    }

    /**
     * Add values to a list, each one once, in the order they were given.
     *
     * @template T
     *
     * @param  list<T>  $known
     * @param  array<T>  $added
     * @return list<T>
     */
    private function merge(array $known, array $added): array
    {
        foreach ($added as $value) {
            // Loose on purpose: two triggers that say the same thing are equal, not identical.
            if (! in_array($value, $known, is_string($value))) {
                $known[] = $value;
            }
        }

        return $known;
    }
}
