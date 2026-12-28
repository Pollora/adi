<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Agent;

use Pollora\Adi\Domain\Exception\InvalidAgentDefinitionException;

/**
 * Hard caps of a run, and of how many runs of one agent go on at once. Always finite: an agent in a loop must end by itself.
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
        public int $maxConcurrentRuns = 3,
    ) {
        foreach (['maxSteps' => $maxSteps, 'maxSeconds' => $maxSeconds, 'maxContextTokens' => $maxContextTokens, 'maxConcurrentRuns' => $maxConcurrentRuns] as $name => $value) {
            if ($value < 1) {
                throw InvalidAgentDefinitionException::limitBelowOne($name, $value);
            }
        }
    }
}
