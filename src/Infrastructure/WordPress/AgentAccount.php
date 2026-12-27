<?php

declare(strict_types=1);

namespace Pollora\Adi\Infrastructure\WordPress;

use Pollora\Adi\Domain\Exception\AgentAccountException;
use WP_Error;
use WP_User;

/**
 * The WordPress user agents act as, with the `adi_agent` role.
 *
 * It starts with no right beyond reading. A site grants what its agents need to
 * the role, such as `wp cap add adi_agent edit_posts`, and every ability still
 * checks it.
 *
 * Nobody signs in with it: its password is random and kept nowhere, its address
 * cannot receive mail, and register() closes the other ways in.
 */
final class AgentAccount
{
    public const string ROLE = 'adi_agent';

    private const string LOGIN = 'adi-agent';

    private const string USER_OPTION = 'pollora_adi_agent_user';

    /** Tells our user apart from one that only took the name. */
    private const string MARKER = 'pollora_adi_agent';

    /**
     * Refuse sign-in, password reset and application passwords to the agent user.
     */
    public function register(): void
    {
        add_filter('wp_authenticate_user', $this->refuseSignIn(...), 100);
        add_filter('allow_password_reset', $this->refuseFor(...), 100, 2);
        add_filter('wp_is_application_passwords_available_for_user', $this->refuseApplicationPassword(...), 100, 2);
    }

    /**
     * The id of the agent user, created on first use.
     *
     * @throws AgentAccountException
     */
    public function id(): int
    {
        return $this->existing() ?? $this->create();
    }

    /**
     * The agent user already there, if any. An id that lost its marker is not trusted.
     */
    private function existing(): ?int
    {
        $id = (int) get_option(self::USER_OPTION, 0);

        return $id > 0 && $this->isAgent($id) ? $id : null;
    }

    /**
     * Whether this user was created to be an agent.
     */
    private function isAgent(int $userId): bool
    {
        return (bool) get_user_meta($userId, self::MARKER, true);
    }

    /**
     * Create the role and the user. A login already taken is never adopted: on a
     * site open to registration, anyone could have claimed it first.
     *
     * @throws AgentAccountException
     */
    private function create(): int
    {
        if (get_role(self::ROLE) === null) {
            add_role(self::ROLE, 'AI agent', ['read' => true]);
        }

        $login = self::LOGIN;

        while (username_exists($login) !== false) {
            $login = self::LOGIN.'-'.strtolower(wp_generate_password(6, false));
        }

        $id = wp_insert_user([
            'user_login' => $login,
            'user_pass' => wp_generate_password(64, true, true),
            'user_email' => $login.'@adi.invalid',
            'display_name' => 'AI agent',
            'role' => self::ROLE,
        ]);

        if ($id instanceof WP_Error) {
            // Two first runs at once: the other one may have just made it.
            return $this->existing() ?? throw AgentAccountException::notCreated($id->get_error_message());
        }

        update_user_meta($id, self::MARKER, 1);
        update_option(self::USER_OPTION, $id);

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
