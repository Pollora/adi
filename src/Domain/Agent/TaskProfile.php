<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Agent;

use Pollora\Adi\Domain\Exception\InvalidAgentDefinitionException;

/**
 * What a task asks of a model. Agents describe a need; routing picks the model.
 *
 * An undeclared sensitivity is `Internal`, not `Public`: forgetting to declare it
 * must not widen the list of providers the data may reach.
 */
final readonly class TaskProfile
{
    /**
     * @throws InvalidAgentDefinitionException When the context size is negative.
     */
    public function __construct(
        public ModelTier $tier = ModelTier::Standard,
        public DataSensitivity $sensitivity = DataSensitivity::Internal,
        public bool $vision = false,
        public int $minContextTokens = 0,
        public bool $interactive = false,
    ) {
        if ($minContextTokens < 0) {
            throw InvalidAgentDefinitionException::negativeLimit('minContextTokens', $minContextTokens);
        }
    }
}
