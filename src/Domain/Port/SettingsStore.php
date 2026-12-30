<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Port;

use Pollora\Adi\Domain\Agent\AgentSettings;
use Pollora\Adi\Domain\Exception\InvalidAgentDefinitionException;

/**
 * Keeps what the admin changed on agents. A store that cannot answer throws: an agent
 * whose settings are unknown does not run.
 */
interface SettingsStore
{
    /**
     * @throws InvalidAgentDefinitionException When what was kept cannot be read.
     */
    public function of(string $agentId): AgentSettings;

    /**
     * @param  int  $userId  Who changed them.
     *
     * @throws InvalidAgentDefinitionException When they cannot be kept.
     */
    public function save(string $agentId, AgentSettings $settings, int $userId): void;
}
