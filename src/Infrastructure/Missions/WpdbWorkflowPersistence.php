<?php

declare(strict_types=1);

namespace Pollora\Adi\Infrastructure\Missions;

use NeuronAI\Workflow\Persistence\PersistenceInterface;
use NeuronAI\Workflow\Workflow;
use Pollora\Adi\Domain\Exception\MissionException;
use Pollora\Adi\Infrastructure\WordPress\MissionSchema;
use Throwable;
use wpdb;

/**
 * The records of the Neuron workflow engine in the database of the site.
 *
 * Neuron's own database store asks for PDO and strict SQL mode, which WordPress turns
 * off. Keys are kept in hexadecimal and values in base64 in plain ASCII columns, and
 * their length is checked here, so that nothing is ever cut short unsaid.
 *
 * The engine rebuilds objects from what it reads back. Each value is therefore signed
 * with a key of the site and the version of the engine, so that a row written by
 * anything else is refused unread.
 */
final readonly class WpdbWorkflowPersistence implements PersistenceInterface
{
    /** The version of neuron-core/neuron-ai required: what it wrote is read by no other. */
    public const string ENGINE = '4.1.39';

    private const int KEY_BYTES = 255;

    public function __construct(private wpdb $database) {}

    public function get(string $partition, string $key): ?string
    {
        $stored = $this->database->get_var($this->database->prepare(
            'SELECT record FROM %i WHERE partition_key = %s AND record_key = %s',
            $this->table(),
            $this->key($partition),
            $this->key($key),
        ));

        if ($this->database->last_error !== '') {
            throw MissionException::storage($this->database->last_error);
        }

        return $stored === null ? null : $this->open($stored);
    }

    /**
     * @param  array<array-key, string>  $records
     */
    public function initializeIfAbsent(string $partition, string $conditionKey, string $initialValue, array $records = []): bool
    {
        return $this->atomically($partition, $conditionKey, function (?string $current) use ($partition, $conditionKey, $initialValue, $records): bool {
            if ($current !== null) {
                return false;
            }

            // A plain insert: of two processes finding nothing, one fails here.
            if ($this->database->query((string) $this->database->prepare('INSERT IGNORE INTO %i (partition_key, record_key, record) VALUES (%s, %s, %s)', $this->table(), $this->key($partition), $this->key($conditionKey), $this->seal($initialValue))) !== 1) {
                return false;
            }

            $this->write($partition, $records);

            return true;
        });
    }

    /**
     * @param  array<array-key, string>  $records
     */
    public function writeIfUnchanged(string $partition, string $conditionKey, string $expectedValue, array $records): bool
    {
        return $this->atomically($partition, $conditionKey, function (?string $current) use ($partition, $expectedValue, $records): bool {
            if ($current !== $this->seal($expectedValue)) {
                return false;
            }

            $this->write($partition, $records);

            return true;
        });
    }

    public function deleteIfUnchanged(string $partition, string $conditionKey, string $expectedValue): bool
    {
        return $this->atomically($partition, $conditionKey, function (?string $current) use ($partition, $expectedValue): bool {
            if ($current !== $this->seal($expectedValue)) {
                return false;
            }

            $this->run($this->database->prepare('DELETE FROM %i WHERE partition_key = %s', $this->table(), $this->key($partition)));

            return true;
        });
    }

    /**
     * Drop every record of one workflow.
     */
    public function forget(string $partition): void
    {
        $this->run($this->database->prepare('DELETE FROM %i WHERE partition_key = %s', $this->table(), $this->key($partition)));
    }

    /**
     * Do some writes with the condition row locked.
     *
     * @param  callable(?string): bool  $work  Given what the condition row holds.
     */
    private function atomically(string $partition, string $conditionKey, callable $work): bool
    {
        $this->run('START TRANSACTION');

        try {
            $current = $this->database->get_var($this->database->prepare(
                'SELECT record FROM %i WHERE partition_key = %s AND record_key = %s FOR UPDATE',
                $this->table(),
                $this->key($partition),
                $this->key($conditionKey),
            ));

            if ($this->database->last_error !== '') {
                throw MissionException::storage($this->database->last_error);
            }

            $done = $work($current === null ? null : (string) $current);
            $this->run('COMMIT');

            return $done;
        } catch (Throwable $error) {
            $this->database->query('ROLLBACK');

            throw $error;
        }
    }

    /**
     * @param  array<array-key, string>  $records
     */
    private function write(string $partition, array $records): void
    {
        foreach ($records as $key => $value) {
            $this->run($this->database->prepare(
                'REPLACE INTO %i (partition_key, record_key, record) VALUES (%s, %s, %s)',
                $this->table(),
                $this->key($partition),
                $this->key((string) $key),
                $this->seal($value),
            ));
        }
    }

    private function run(?string $query): void
    {
        if ($query === null || $this->database->query($query) === false) {
            throw MissionException::storage($this->database->last_error);
        }
    }

    private function seal(string $value): string
    {
        $encoded = base64_encode($value);

        return $encoded.':'.hash_hmac('sha256', Workflow::class.'@'.self::ENGINE.':'.$encoded, wp_salt('secure_auth'));
    }

    /**
     * @throws UnreadableWorkflowException
     */
    private function open(string $stored): string
    {
        $encoded = explode(':', $stored, 2)[0];
        $value = base64_decode($encoded, true);

        if ($value === false || ! hash_equals($this->seal($value), $stored)) {
            throw UnreadableWorkflowException::record();
        }

        return $value;
    }

    private function key(string $key): string
    {
        if (strlen($key) > self::KEY_BYTES) {
            throw MissionException::storage('a workflow key is too long.');
        }

        return bin2hex($key);
    }

    private function table(): string
    {
        return (new MissionSchema($this->database))->workflows();
    }
}
