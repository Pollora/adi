<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Agent;

use Pollora\Adi\Domain\Exception\InvalidAgentDefinitionException;
use Pollora\Adi\Domain\Money;

/**
 * An agent created in the admin, as it is kept. Every write it makes waits for a person.
 */
final readonly class AuthoredAgent
{
    /**
     * @param  list<string>  $abilities
     * @param  string  $schedule  A WP-Cron recurrence, or an empty string for none.
     *
     * @throws InvalidAgentDefinitionException
     */
    public function __construct(
        public string $id,
        public string $label,
        public string $instructions,
        public array $abilities,
        public ModelTier $tier = ModelTier::Standard,
        public DataSensitivity $sensitivity = DataSensitivity::Internal,
        public ?Money $perRun = null,
        public ?Money $perMonth = null,
        public string $schedule = '',
    ) {
        if (trim($label) === '' || trim($instructions) === '' || $abilities === []) {
            throw InvalidAgentDefinitionException::incompleteAuthored($id);
        }

        // Refuses a run that may spend more than the month.
        new AgentBudget($perRun, $perMonth);
    }
}
