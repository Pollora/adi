<?php

declare(strict_types=1);

namespace Pollora\Adi\Infrastructure\WordPress;

use Pollora\Adi\Domain\Access\Capability;
use Pollora\Adi\Domain\Exception\AgentAccountException;
use Pollora\Adi\Domain\Port\Reviewers;
use WP_Error;
use WP_User;

/**
 * The WordPress user each agent acts as, one per agent, with the `adi_agent` role.
 *
 * It starts with no right beyond reading. A site grants each agent what it needs
 * on its own account, such as `wp user add-cap adi-writer edit_posts`, so that
 * one agent never holds what another was given, and every ability still checks it.
 *
 * Nobody signs in with it: its password is random and kept nowhere, its address
 * cannot receive mail, and register() closes the other ways in. It also keeps
 * the rights on agents from those users, whatever role they are given.
 */
final class AgentAccount implements Reviewers
{
    public const string ROLE = 'adi_agent';

    private const string LOGIN_PREFIX = 'adi-';

    /** WordPress refuses a login over 60 characters; a suffix may still be added. */
    private const int LOGIN_LENGTH = 50;

    private const string USER_OPTION_PREFIX = 'pollora_adi_agent_user_';

    /** Holds the agent's id: tells its user apart from one that only took the name. */
    private const string MARKER = 'pollora_adi_agent';

    /**
     * Refuse sign-in, password reset, application passwords and rights on agents to agent users.
     */
    public function register(): void
    {
        add_filter('wp_authenticate_user', $this->refuseSignIn(...), 100);
        add_filter('allow_password_reset', $this->refuseFor(...), 100, 2);
        add_filter('wp_is_application_passwords_available_for_user', $this->refuseApplicationPassword(...), 100, 2);
        add_filter('user_has_cap', $this->withoutRightsOnAgents(...), 100, 4);
    }

    /**
     * {@inheritDoc}
     */
    public function isPerson(int $userId): bool
    {
        return $userId > 0 && get_userdata($userId) !== false && ! $this->isAgent($userId);
    }

    /**
     * {@inheritDoc}
     */
    public function mayApprove(int $userId): bool
    {
        return $this->may($userId, Capability::Approve);
    }

    /**
     * Whether this is a person who holds a right on agents.
     */
    public function may(int $userId, Capability $capability): bool
    {
        return $this->isPerson($userId) && user_can($userId, $capability->value);
    }

    /**
     * The id of the user of an agent, created on first use.
     *
     * @param  string  $agent  Id of the agent, as declared.
     *
     * @throws AgentAccountException
     */
    public function id(string $agent): int
    {
        return $this->existing($agent) ?? $this->create($agent);
    }

    /**
     * Whether an agent with this id was ever given a user.
     */
    public function had(string $agent): bool
    {
        return get_option(self::USER_OPTION_PREFIX.$agent) !== false;
    }

    /**
     * The user of this agent already there, if any. An id that lost its marker is not trusted.
     */
    private function existing(string $agent): ?int
    {
        $id = (int) get_option(self::USER_OPTION_PREFIX.$agent, 0);

        return $id > 0 && get_user_meta($id, self::MARKER, true) === $agent ? $id : null;
    }

    /**
     * Whether this user was created to be an agent.
     */
    private function isAgent(int $userId): bool
    {
        return (string) get_user_meta($userId, self::MARKER, true) !== '';
    }

    /**
     * Create the role and the user. A login already taken is never adopted: on a
     * site open to registration, anyone could have claimed it first.
     *
     * @throws AgentAccountException
     */
    private function create(string $agent): int
    {
        if (get_role(self::ROLE) === null) {
            add_role(self::ROLE, 'AI agent', ['read' => true]);
        }

        $name = substr(self::LOGIN_PREFIX.$agent, 0, self::LOGIN_LENGTH);
        $login = $name;

        while (username_exists($login) !== false) {
            $login = $name.'-'.strtolower(wp_generate_password(6, false));
        }

        $id = wp_insert_user([
            'user_login' => $login,
            'user_pass' => wp_generate_password(64, true, true),
            'user_email' => $login.'@adi.invalid',
            'display_name' => sprintf('AI agent (%s)', $agent),
            'role' => self::ROLE,
        ]);

        if ($id instanceof WP_Error) {
            // Two first runs at once: the other one may have just made it.
            return $this->existing($agent) ?? throw AgentAccountException::notCreated($id->get_error_message());
        }

        update_user_meta($id, self::MARKER, $agent);
        update_option(self::USER_OPTION_PREFIX.$agent, $id, false);

        return $id;
    }

    /**
     * Turn a sign-in of the agent user into an error.
     */
    private function refuseSignIn(WP_User|WP_Error $user): WP_User|WP_Error
    {
        if ($user instanceof WP_User && $this->isAgent($user->ID)) {
            return new WP_Error('pollora_adi_agent_sign_in', 'This account runs AI agents and cannot sign in.');
        }

        return $user;
    }

    /**
     * No right on agents for the agent user, so that none approves or configures another.
     *
     * @param  array<string, bool>  $held
     * @param  array<int, string>  $required
     * @param  array<int, mixed>  $arguments
     * @return array<string, bool>
     */
    private function withoutRightsOnAgents(array $held, array $required, array $arguments, WP_User $user): array
    {
        $rights = array_map(static fn (Capability $case): string => $case->value, Capability::cases());

        // Asked at every capability check of the site: the user is only looked up when it matters.
        if (array_intersect($required, $rights) === [] || ! $this->isAgent($user->ID)) {
            return $held;
        }

        return array_diff_key($held, array_flip($rights));
    }

    /**
     * No password reset for the agent user.
     */
    private function refuseFor(bool|WP_Error $allowed, int $userId): bool|WP_Error
    {
        return $this->isAgent($userId) ? false : $allowed;
    }

    /**
     * No application password for the agent user.
     */
    private function refuseApplicationPassword(bool $available, WP_User $user): bool
    {
        return $this->isAgent($user->ID) ? false : $available;
    }
}
