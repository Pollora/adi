<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Agent;

use Pollora\Adi\Domain\Exception\InvalidAgentDefinitionException;

/**
 * Everything adi knows about an agent, whatever way it was declared.
 *
 * Attributes, the fluent API and the admin all produce this object. It holds
 * plain values only, so discovery can cache it and two declarations of the same
 * agent can be compared.
 */
final readonly class AgentDefinition
{
    /** The namespace of the abilities adi offers to outside assistants. */
    public const string OWN_ABILITIES = 'adi/';

    private const string ID_PATTERN = '/^[a-z0-9]+(?:-[a-z0-9]+)*\z/';

    private const string ABILITY_PATTERN = '/^[a-z0-9-]+(?:\/[a-z0-9-]+)+\z/';

    public string $label;

    /** The shape the answer must have, or null for free text. */
    public ?OutputSchema $outputSchema;

    /**
     * @param  string  $id  Lowercase words separated by dashes, unique on the site.
     * @param  list<string>  $abilities  The only abilities the agent may call.
     * @param  string  $label  Name shown to people; the id when left empty.
     * @param  list<Trigger>  $triggers
     * @param  list<AdminField>  $adminEditable
     * @param  class-string|null  $output  Class whose properties describe the answer, or null for free text.
     * @param  bool  $enabled  False once the admin switched it off.
     *
     * @throws InvalidAgentDefinitionException When the agent could not run safely as declared.
     */
    public function __construct(
        public string $id,
        public string $instructions,
        public array $abilities = [],
        string $label = '',
        public TaskProfile $profile = new TaskProfile,
        public AgentBudget $budget = new AgentBudget,
        public Policy $policy = new Policy,
        public array $triggers = [],
        public array $adminEditable = [],
        public ?string $output = null,
        public bool $enabled = true,
        public ?int $minutesSaved = null,
    ) {
        if ($minutesSaved !== null && $minutesSaved < 1) {
            throw InvalidAgentDefinitionException::noTimeSaved($id);
        }

        if (preg_match(self::ID_PATTERN, $id) !== 1) {
            throw InvalidAgentDefinitionException::malformedId($id);
        }

        if (trim($instructions) === '') {
            throw InvalidAgentDefinitionException::missingInstructions($id);
        }

        foreach ($abilities as $ability) {
            if (preg_match(self::ABILITY_PATTERN, $ability) !== 1) {
                throw InvalidAgentDefinitionException::malformedAbility($id, $ability);
            }
        }

        // An agent that could start agents would multiply itself past every budget meant for one.
        foreach ($abilities as $ability) {
            if (str_starts_with($ability, self::OWN_ABILITIES)) {
                throw InvalidAgentDefinitionException::givenOwnAbility($id, $ability);
            }
        }

        // Asking approval for a tool the agent cannot call is a typo that would leave the real one unguarded.
        foreach ($policy->approvalFor as $ability) {
            if (! in_array($ability, $abilities, true)) {
                throw InvalidAgentDefinitionException::approvalForUnusedAbility($id, $ability);
            }
        }

        $this->label = trim($label) === '' ? $id : $label;
        $this->outputSchema = $output === null ? null : OutputSchema::of($output);
    }

    /**
     * Whether the agent was given this ability.
     */
    public function mayUse(string $ability): bool
    {
        return in_array($ability, $this->abilities, true);
    }

    /**
     * Whether the admin may change this setting. Anything not listed is locked.
     */
    public function isAdminEditable(AdminField $field): bool
    {
        return in_array($field, $this->adminEditable, true);
    }
}
