<?php

declare(strict_types=1);

namespace Pollora\Adi\Infrastructure\WordPress;

use wpdb;

/**
 * The table of the agents created in the admin.
 */
final readonly class AgentSchema
{
    private const string VERSION = '1';

    private const string VERSION_OPTION = 'adi_agent_schema';

    public function __construct(private wpdb $database) {}

    public function table(): string
    {
        return $this->database->prefix.'adi_agents';
    }

    /**
     * Create the table. Does nothing once up to date.
     */
    public function install(): void
    {
        if (get_option(self::VERSION_OPTION) === self::VERSION) {
            return;
        }

        require_once ABSPATH.'wp-admin/includes/upgrade.php';

        dbDelta(sprintf(
            'CREATE TABLE %s (
                id varchar(64) NOT NULL,
                definition longtext NOT NULL,
                updated_by bigint(20) unsigned NOT NULL DEFAULT 0,
                updated_at datetime NOT NULL,
                PRIMARY KEY  (id)
            ) ENGINE=InnoDB %s;',
            $this->table(),
            $this->database->get_charset_collate(),
        ));

        if ($this->database->get_var($this->database->prepare('SHOW TABLES LIKE %s', $this->database->esc_like($this->table()))) !== null) {
            update_option(self::VERSION_OPTION, self::VERSION);
        }
    }
}
