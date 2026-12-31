<?php

declare(strict_types=1);

namespace Pollora\Adi\Infrastructure\WordPress;

use Pollora\Adi\Domain\Exception\BudgetLedgerException;
use wpdb;

/**
 * The two tables of the budget ledger: what each envelope holds, and each reservation.
 *
 * Both are InnoDB: a reservation spanning several envelopes is one transaction.
 */
final class LedgerSchema
{
    private const string VERSION = '3';

    private const string VERSION_OPTION = 'pollora_adi_ledger_version';

    /**
     * @param  wpdb  $database  The database of the site.
     */
    public function __construct(private readonly wpdb $database) {}

    /**
     * Create or update the tables. Cheap once done: call it when your code boots or is activated.
     *
     * @throws BudgetLedgerException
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
                envelope varchar(191) NOT NULL,
                spent bigint(20) unsigned NOT NULL DEFAULT 0,
                reserved bigint(20) unsigned NOT NULL DEFAULT 0,
                revision bigint(20) unsigned NOT NULL DEFAULT 0,
                cap bigint(20) unsigned DEFAULT NULL,
                alerted tinyint(1) NOT NULL DEFAULT 0,
                PRIMARY KEY  (envelope)
            ) ENGINE=InnoDB %s;',
            $this->budgets(),
            $collate,
        ));

        dbDelta(sprintf(
            'CREATE TABLE %s (
                id char(36) NOT NULL,
                run_id varchar(64) NOT NULL,
                envelopes text NOT NULL,
                amount bigint(20) unsigned NOT NULL,
                debited bigint(20) unsigned DEFAULT NULL,
                released tinyint(1) NOT NULL DEFAULT 0,
                expires_at datetime NOT NULL,
                PRIMARY KEY  (id),
                KEY open_reservations (released, expires_at),
                KEY run_id (run_id)
            ) ENGINE=InnoDB %s;',
            $this->ledger(),
            $collate,
        ));

        dbDelta(sprintf(
            'CREATE TABLE %s (
                bucket varchar(191) NOT NULL,
                minute bigint(20) unsigned NOT NULL,
                calls int(10) unsigned NOT NULL DEFAULT 0,
                PRIMARY KEY  (bucket),
                KEY minute (minute)
            ) ENGINE=InnoDB %s;',
            $this->rates(),
            $collate,
        ));

        // dbDelta() reports nothing on failure: look for the tables before recording that they are there.
        foreach ([$this->budgets(), $this->ledger(), $this->rates()] as $table) {
            if ($this->database->get_var($this->database->prepare('SHOW TABLES LIKE %s', $this->database->esc_like($table))) !== $table) {
                throw BudgetLedgerException::missingTable($table);
            }
        }

        update_option(self::VERSION_OPTION, self::VERSION);
    }

    /**
     * Table of the envelopes, prefixed for this site.
     */
    public function budgets(): string
    {
        return $this->database->prefix.'adi_budgets';
    }

    /**
     * Table of the calls counted per minute, prefixed for this site.
     */
    public function rates(): string
    {
        return $this->database->prefix.'adi_rates';
    }

    /**
     * Table of the reservations, prefixed for this site.
     */
    public function ledger(): string
    {
        return $this->database->prefix.'adi_ledger';
    }
}
