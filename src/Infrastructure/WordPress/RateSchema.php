<?php

declare(strict_types=1);

namespace Pollora\Adi\Infrastructure\WordPress;

use Pollora\Adi\Domain\Exception\BudgetLedgerException;
use wpdb;

/**
 * The table of the calls counted per minute.
 */
final class RateSchema
{
    private const string VERSION = '1';

    private const string VERSION_OPTION = 'pollora_adi_rates_version';

    public function __construct(private readonly wpdb $database) {}

    /**
     * Create or update the table. Cheap once done: call it when your code boots or is activated.
     *
     * @throws BudgetLedgerException
     */
    public function install(): void
    {
        if (get_option(self::VERSION_OPTION) === self::VERSION) {
            return;
        }

        require_once ABSPATH.'wp-admin/includes/upgrade.php';

        dbDelta(sprintf(
            'CREATE TABLE %s (
                bucket varchar(191) NOT NULL,
                minute bigint(20) unsigned NOT NULL,
                calls int(10) unsigned NOT NULL DEFAULT 0,
                PRIMARY KEY  (bucket),
                KEY minute (minute)
            ) ENGINE=InnoDB %s;',
            $this->table(),
            $this->database->get_charset_collate(),
        ));

        // dbDelta() reports nothing on failure: look for the table before recording that it is there.
        if ($this->database->get_var($this->database->prepare('SHOW TABLES LIKE %s', $this->database->esc_like($this->table()))) !== $this->table()) {
            throw BudgetLedgerException::missingTable($this->table());
        }

        update_option(self::VERSION_OPTION, self::VERSION);
    }

    public function table(): string
    {
        return $this->database->prefix.'adi_rates';
    }
}
