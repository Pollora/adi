<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Port;

use Pollora\Adi\Domain\Agent\AuthoredAgent;
use Pollora\Adi\Domain\Exception\InvalidAgentDefinitionException;

/**
 * Keeps the agents created in the admin.
 */
interface AuthoredAgentStore
{
    /**
     * @return array<string, AuthoredAgent|null> By id; null for one that cannot be read.
     *
     * @throws InvalidAgentDefinitionException When none can be listed.
     */
    public function all(): array;

    /**
     * Read anew each time, so that a process at work sees a change.
     *
     * @throws InvalidAgentDefinitionException When it cannot be read.
     */
    public function find(string $id): ?AuthoredAgent;

    /**
     * @throws InvalidAgentDefinitionException When it cannot be kept, or the id is taken.
     */
    public function add(AuthoredAgent $agent, int $userId): void;

    /**
     * @throws InvalidAgentDefinitionException When it cannot be kept.
     */
    public function update(AuthoredAgent $agent, int $userId): void;

    /**
     * @throws InvalidAgentDefinitionException When it cannot be removed.
     */
    public function delete(string $id): void;
}
