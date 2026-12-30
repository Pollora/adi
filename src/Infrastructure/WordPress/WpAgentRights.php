<?php

declare(strict_types=1);

namespace Pollora\Adi\Infrastructure\WordPress;

use Pollora\Adi\Domain\Port\AgentRights;
use WP_User;

/**
 * Rights added to the user of an agent, and remembered so that only those are taken back.
 */
final readonly class WpAgentRights implements AgentRights
{
    private const string GRANTED = 'pollora_adi_granted';

    public function __construct(private AgentAccount $account = new AgentAccount) {}

    /**
     * {@inheritDoc}
     */
    public function missing(int $userId, array $capabilities): array
    {
        return array_values(array_filter($capabilities, static fn (string $one): bool => ! user_can($userId, $one)));
    }

    /**
     * {@inheritDoc}
     */
    public function exists(string $agentId): bool
    {
        return $this->account->had($agentId);
    }

    /**
     * {@inheritDoc}
     */
    public function grant(string $agentId, array $capabilities): void
    {
        $user = new WP_User($this->account->id($agentId));
        $before = array_values(array_filter((array) get_user_meta($user->ID, self::GRANTED, true), is_string(...)));

        foreach (array_diff($before, $capabilities) as $capability) {
            $user->remove_cap($capability);
        }

        $given = array_values(array_intersect($before, $capabilities));

        foreach (array_diff($capabilities, $given) as $capability) {
            // One the site had already given is not ours to take back.
            if (! array_key_exists($capability, $user->caps)) {
                $user->add_cap($capability);
                $given[] = $capability;
            }
        }

        update_user_meta($user->ID, self::GRANTED, $given);
    }
}
