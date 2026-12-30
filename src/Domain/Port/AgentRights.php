<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Port;

use Pollora\Adi\Domain\Exception\AgentAccountException;

/**
 * The rights of the users agents act as.
 */
interface AgentRights
{
    /**
     * @param  list<string>  $capabilities
     * @return list<string> Those this person does not hold.
     */
    public function missing(int $userId, array $capabilities): array;

    /**
     * Whether an agent already had a user, even one that is gone since.
     */
    public function exists(string $agentId): bool;

    /**
     * Give the user of an agent these rights, and take back those given before that
     * are not among them. Rights the site gave otherwise are left alone.
     *
     * @param  list<string>  $capabilities
     *
     * @throws AgentAccountException
     */
    public function grant(string $agentId, array $capabilities): void;
}
