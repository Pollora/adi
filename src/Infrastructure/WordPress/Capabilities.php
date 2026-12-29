<?php

declare(strict_types=1);

namespace Pollora\Adi\Infrastructure\WordPress;

use Pollora\Adi\Domain\Access\Capability;
use WP_Role;

/**
 * Gives the roles of a site the rights on agents: each one once.
 *
 * A right a site took back from a role is not given again.
 */
final class Capabilities
{
    /** The rights already given to the roles. */
    private const string OPTION = 'pollora_adi_capabilities';

    /**
     * Call once when your code boots: an update does not fire activation.
     */
    public function install(): void
    {
        $recorded = (array) get_option(self::OPTION, []);
        $given = $recorded;

        foreach (Capability::cases() as $capability) {
            if (! in_array($capability->value, $given, true) && $this->grant($capability)) {
                $given[] = $capability->value;
            }
        }

        if ($given !== $recorded) {
            update_option(self::OPTION, $given);
        }
    }

    /**
     * Take every right on agents back from every role, such as when your plugin is uninstalled.
     */
    public function uninstall(): void
    {
        foreach (wp_roles()->role_objects as $role) {
            foreach (Capability::cases() as $capability) {
                if (isset($role->capabilities[$capability->value])) {
                    $role->remove_cap($capability->value);
                }
            }
        }

        delete_option(self::OPTION);
    }

    /**
     * Give one right to its default roles that exist.
     *
     * @return bool False when none of them does, or when one of them did not keep it: it is tried again later.
     */
    private function grant(Capability $capability): bool
    {
        $given = [];

        foreach ($this->rolesFor($capability) as $name) {
            $role = get_role($name);

            if ($role instanceof WP_Role) {
                $role->add_cap($capability->value);
                $given[] = $name;
            }
        }

        return $given !== [] && $this->stored($given, $capability);
    }

    /**
     * Whether the database holds the right: add_cap() says nothing when writing fails, and
     * writes nothing on a site whose roles are defined in code.
     *
     * @param  list<string>  $names
     */
    private function stored(array $names, Capability $capability): bool
    {
        $roles = (array) get_option(wp_roles()->role_key, []);

        foreach ($names as $name) {
            if (! isset($roles[$name]['capabilities'][$capability->value])) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return list<string>
     */
    private function rolesFor(Capability $capability): array
    {
        return match ($capability) {
            Capability::View, Capability::RunTasks, Capability::Approve => ['administrator', 'editor'],
            Capability::ManageAgents, Capability::ManageBudgets, Capability::KillSwitch => ['administrator'],
        };
    }
}
