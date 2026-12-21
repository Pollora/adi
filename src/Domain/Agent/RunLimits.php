<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Agent;

use Pollora\Adi\Domain\Exception\InvalidAgentDefinitionException;

/**
 * Hard caps of a run. Always finite: an agent in a loop must end by itself.
 */
final readonly class RunLimits
{
    /**
     * @throws InvalidAgentDefinitionException When a limit is below 1.
     */
    public function __construct(
        public int $maxSteps = 20,
        public int $maxSeconds = 300,
        public int $maxContextTokens = 100_000,
    ) {
        foreach (['maxSteps' => $maxSteps, 'maxSeconds' => $maxSeconds, 'maxContextTokens' => $maxContextTokens] as $name => $value) {
            if ($value < 1) {
                throw InvalidAgentDefinitionException::limitBelowOne($name, $value);
            }
        }
    }
}
