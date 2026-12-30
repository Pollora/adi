<?php

declare(strict_types=1);

namespace Pollora\Adi\Infrastructure\WordPress;

use Pollora\Adi\Domain\Exception\KillSwitchException;
use Pollora\Adi\Domain\Port\KillSwitch;
use Pollora\Adi\Domain\Port\StopState;
use wpdb;

/**
 * The kill switch in the options table, one row per stop.
 *
 * The rows are read and written by query, never through get_option(): a worker keeps
 * the options it read when it started. One row per stop, so that two administrators
 * cannot undo each other by rewriting a list.
 */
final readonly class WpdbKillSwitch implements KillSwitch, StopState
{
    private const string ALL = 'adi_stop';

    public function __construct(private wpdb $database) {}

    /**
     * {@inheritDoc}
     */
    public function stop(?string $agentId = null): void
    {
        $written = $this->database->replace(
            $this->database->options,
            ['option_name' => $this->name($agentId), 'option_value' => '1', 'autoload' => 'off'],
        );

        if ($written === false) {
            throw KillSwitchException::writeFailed($this->database->last_error);
        }
    }

    /**
     * {@inheritDoc}
     */
    public function resume(?string $agentId = null): void
    {
        if ($this->database->delete($this->database->options, ['option_name' => $this->name($agentId)]) === false) {
            throw KillSwitchException::writeFailed($this->database->last_error);
        }
    }

    /**
     * {@inheritDoc}
     */
    public function stops(string $agentId): bool
    {
        $stops = $this->database->get_var($this->database->prepare(
            'SELECT COUNT(*) FROM %i WHERE option_name IN (%s, %s)',
            $this->database->options,
            $this->name(null),
            $this->name($agentId),
        ));

        // A count is never null: null means the question was not answered.
        if ($stops === null || $this->database->last_error !== '') {
            throw KillSwitchException::readFailed($this->database->last_error);
        }

        return (int) $stops > 0;
    }

    public function stopsAll(): bool
    {
        $stops = $this->database->get_var($this->database->prepare('SELECT COUNT(*) FROM %i WHERE option_name = %s', $this->database->options, $this->name(null)));

        if ($stops === null || $this->database->last_error !== '') {
            throw KillSwitchException::readFailed($this->database->last_error);
        }

        return (int) $stops > 0;
    }

    private function name(?string $agentId): string
    {
        return $agentId === null ? self::ALL : self::ALL.':'.$agentId;
    }
}
