<?php

declare(strict_types=1);

namespace Pollora\Adi\Infrastructure\WordPress;

use Pollora\Adi\Domain\Exception\RunStoreException;
use wpdb;

/**
 * The tables of the runs: their state, their facts, their conversation, their approvals
 * and their changesets.
 */
final class RunSchema
{
    private const string VERSION = '8';

    private const string VERSION_OPTION = 'pollora_adi_runs_version';

    /**
     * @param  wpdb  $database  The database of the site.
     */
    public function __construct(private readonly wpdb $database) {}

    /**
     * Create or update the tables. Cheap once done: call it when your code boots or is activated.
     *
     * @throws RunStoreException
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
                agent_id varchar(191) NOT NULL,
                trigger_type varchar(20) NOT NULL,
                trigger_name varchar(191) NOT NULL,
                idempotency_key char(64) NOT NULL,
                inputs longtext NOT NULL,
                initiated_by bigint(20) unsigned DEFAULT NULL,
                status varchar(20) NOT NULL,
                cost bigint(20) unsigned NOT NULL DEFAULT 0,
                steps int(10) unsigned NOT NULL DEFAULT 0,
                queued_at datetime NOT NULL,
                changed_at datetime NOT NULL,
                reason text DEFAULT NULL,
                revision bigint(20) unsigned NOT NULL DEFAULT 0,
                purged tinyint(1) NOT NULL DEFAULT 0,
                dry_run tinyint(1) NOT NULL DEFAULT 0,
                delegated tinyint(1) NOT NULL DEFAULT 0,
                PRIMARY KEY  (id),
                UNIQUE KEY idempotency_key (idempotency_key),
                KEY status_changed (status, changed_at),
                KEY agent_status (agent_id, status),
                KEY queued_at (queued_at),
                KEY retention (purged, status, changed_at)
            ) ENGINE=InnoDB %s;',
            $this->runs(),
            $collate,
        ));

        dbDelta(sprintf(
            'CREATE TABLE %s (
                id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                run_id char(36) NOT NULL,
                type varchar(32) NOT NULL,
                happened_at datetime NOT NULL,
                details longtext NOT NULL,
                redacted tinyint(1) NOT NULL DEFAULT 0,
                PRIMARY KEY  (id),
                KEY run_id (run_id),
                KEY happened_at (happened_at),
                KEY retention (redacted, run_id)
            ) ENGINE=InnoDB %s;',
            $this->events(),
            $collate,
        ));

        dbDelta(sprintf(
            'CREATE TABLE %s (
                run_id char(36) NOT NULL,
                seq int(10) unsigned NOT NULL,
                message longtext NOT NULL,
                PRIMARY KEY  (run_id, seq)
            ) ENGINE=InnoDB %s;',
            $this->messages(),
            $collate,
        ));

        dbDelta(sprintf(
            'CREATE TABLE %s (
                id char(36) NOT NULL,
                run_id char(36) NOT NULL,
                message_seq int(10) unsigned NOT NULL,
                call_index int(10) unsigned NOT NULL,
                ability varchar(191) NOT NULL,
                arguments longtext NOT NULL,
                fingerprint char(64) NOT NULL,
                requested_at datetime NOT NULL,
                approved tinyint(1) DEFAULT NULL,
                decided_by bigint(20) unsigned DEFAULT NULL,
                decided_at datetime DEFAULT NULL,
                comment text DEFAULT NULL,
                editorial_owner bigint(20) unsigned DEFAULT NULL,
                edited_arguments longtext DEFAULT NULL,
                redacted tinyint(1) NOT NULL DEFAULT 0,
                PRIMARY KEY  (id),
                UNIQUE KEY call_place (run_id, message_seq, call_index),
                KEY decision (approved, requested_at),
                KEY retention (redacted, run_id)
            ) ENGINE=InnoDB %s;',
            $this->approvals(),
            $collate,
        ));

        dbDelta(sprintf(
            'CREATE TABLE %s (
                id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                run_id char(36) NOT NULL,
                call_id varchar(191) NOT NULL,
                message_seq int(10) unsigned DEFAULT NULL,
                call_index int(10) unsigned DEFAULT NULL,
                change_rank int(10) unsigned NOT NULL DEFAULT 0,
                ability varchar(191) NOT NULL,
                arguments longtext NOT NULL,
                object_type varchar(64) NOT NULL,
                object_id varchar(191) DEFAULT NULL,
                before_state longtext NOT NULL,
                after_state longtext NOT NULL,
                before_fingerprint char(64) DEFAULT NULL,
                reversible tinyint(1) NOT NULL,
                status varchar(20) NOT NULL,
                created_at datetime NOT NULL,
                redacted tinyint(1) NOT NULL DEFAULT 0,
                PRIMARY KEY  (id),
                KEY run_id (run_id),
                KEY object (object_type, object_id),
                KEY retention (redacted, run_id)
            ) ENGINE=InnoDB %s;',
            $this->changesets(),
            $collate,
        ));

        dbDelta(sprintf(
            'CREATE TABLE %s (
                id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                agent_id varchar(191) NOT NULL,
                dataset varchar(64) NOT NULL,
                model varchar(191) NOT NULL,
                cases int(10) unsigned NOT NULL,
                ran int(10) unsigned NOT NULL,
                passed int(10) unsigned NOT NULL,
                score int(10) unsigned NOT NULL,
                cost bigint(20) unsigned NOT NULL,
                seconds int(10) unsigned NOT NULL,
                stopped text NOT NULL,
                run_at datetime NOT NULL,
                PRIMARY KEY  (id),
                KEY agent (agent_id, dataset)
            ) ENGINE=InnoDB %s;',
            $this->evaluations(),
            $collate,
        ));

        // dbDelta() reports nothing on failure: look for the tables before recording that they are there.
        foreach ([$this->runs(), $this->events(), $this->messages(), $this->approvals(), $this->changesets(), $this->evaluations()] as $table) {
            if ($this->database->get_var($this->database->prepare('SHOW TABLES LIKE %s', $this->database->esc_like($table))) !== $table) {
                throw RunStoreException::missingTable($table);
            }
        }

        // A table that was there may not have taken its new column: without it, nothing would ever be
        // purged, or a dry run could not be told from a real one.
        foreach ([[$this->runs(), 'purged'], [$this->runs(), 'dry_run'], [$this->events(), 'redacted'], [$this->approvals(), 'redacted'], [$this->approvals(), 'edited_arguments']] as [$table, $column]) {
            if ($this->database->get_var($this->database->prepare('SHOW COLUMNS FROM %i LIKE %s', $table, $column)) !== $column) {
                throw RunStoreException::missingColumn($table, $column);
            }
        }

        update_option(self::VERSION_OPTION, self::VERSION);
    }

    /**
     * Table of the runs, prefixed for this site.
     */
    public function runs(): string
    {
        return $this->database->prefix.'adi_runs';
    }

    /**
     * Table of the journal, prefixed for this site.
     */
    public function events(): string
    {
        return $this->database->prefix.'adi_run_events';
    }

    /**
     * Table of the conversations, prefixed for this site.
     */
    public function messages(): string
    {
        return $this->database->prefix.'adi_run_messages';
    }

    /**
     * Table of the approval requests and decisions, prefixed for this site.
     */
    public function approvals(): string
    {
        return $this->database->prefix.'adi_approvals';
    }

    /**
     * Table of the changesets, prefixed for this site.
     */
    public function changesets(): string
    {
        return $this->database->prefix.'adi_changesets';
    }

    /**
     * Table of the evaluation reports, prefixed for this site.
     */
    public function evaluations(): string
    {
        return $this->database->prefix.'adi_evaluations';
    }
}
