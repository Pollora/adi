<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Agent;

use Pollora\Adi\Domain\Exception\InvalidAgentDefinitionException;
use Pollora\Adi\Domain\Money;

/**
 * What an agent may spend. A null cap leaves that level to the site's own envelope.
 */
final readonly class AgentBudget
{
    /**
     * @throws InvalidAgentDefinitionException When one run may spend more than the month.
     */
    public function __construct(
        public ?Money $perRun = null,
        public ?Money $perMonth = null,
        public OnExceed $onExceed = OnExceed::Stop,
    ) {
        if ($perRun instanceof Money && $perMonth instanceof Money && $perRun->isGreaterThan($perMonth)) {
            throw InvalidAgentDefinitionException::runBudgetAboveMonth();
        }
    }
}
