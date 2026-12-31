<?php

declare(strict_types=1);

namespace Pollora\Adi\Infrastructure\WordPress;

use wpdb;

/**
 * The tables of the missions: where each stands, and where the workflow engine keeps its pauses.
 */
final readonly class MissionSchema
{
    private const string VERSION = '1';

    private const string VERSION_OPTION = 'adi_mission_schema';

    public function __construct(private wpdb $database) {}

    public function missions(): string
    {
        return $this->database->prefix.'adi_missions';
    }

    public function workflows(): string
    {
        return $this->database->prefix.'adi_workflows';
    }

    /**
     * Create the tables. Does nothing once up to date.
     */
    public function install(): void
    {
        if (get_option(self::VERSION_OPTION) === self::VERSION) {
            return;
        }

        require_once ABSPATH.'wp-admin/includes/upgrade.php';

        $collate = $this->database->get_charset_collate();

        dbDelta(sprintf(
            'CREATE TABLE %s (
                id char(36) NOT NULL,
                status varchar(16) NOT NULL,
                revision bigint(20) unsigned NOT NULL DEFAULT 0,
                erased tinyint(1) NOT NULL DEFAULT 0,
                closed tinyint(1) NOT NULL DEFAULT 0,
                record longtext NOT NULL,
                created_at datetime NOT NULL,
                changed_at datetime NOT NULL,
                PRIMARY KEY  (id),
                KEY status (status, changed_at),
                KEY created_at (created_at),
                KEY closed (closed, changed_at)
            ) ENGINE=InnoDB %s;',
            $this->missions(),
            $collate,
        ));

        // Keys are written in hexadecimal and values in base64: a plain character set keeps both whole.
        dbDelta(sprintf(
            'CREATE TABLE %s (
                partition_key varchar(510) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                record_key varchar(510) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                record longtext CHARACTER SET ascii NOT NULL,
                PRIMARY KEY  (partition_key, record_key)
            ) ENGINE=InnoDB;',
            $this->workflows(),
        ));

        foreach ([$this->missions(), $this->workflows()] as $table) {
            if ($this->database->get_var($this->database->prepare('SHOW TABLES LIKE %s', $this->database->esc_like($table))) === null) {
                return;
            }
        }

        update_option(self::VERSION_OPTION, self::VERSION);
    }
}
