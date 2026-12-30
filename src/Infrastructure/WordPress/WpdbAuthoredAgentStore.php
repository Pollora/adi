<?php

declare(strict_types=1);

namespace Pollora\Adi\Infrastructure\WordPress;

use Pollora\Adi\Domain\Agent\AuthoredAgent;
use Pollora\Adi\Domain\Agent\DataSensitivity;
use Pollora\Adi\Domain\Agent\ModelTier;
use Pollora\Adi\Domain\Exception\InvalidAgentDefinitionException;
use Pollora\Adi\Domain\Money;
use Pollora\Adi\Domain\Port\AuthoredAgentStore;
use Throwable;
use wpdb;

/**
 * One row per agent in the table of AgentSchema.
 */
final readonly class WpdbAuthoredAgentStore implements AuthoredAgentStore
{
    public function __construct(private wpdb $database) {}

    /**
     * {@inheritDoc}
     */
    public function all(): array
    {
        $rows = $this->database->get_results($this->database->prepare('SELECT id, definition FROM %i ORDER BY id', $this->table()), ARRAY_A);

        if ($this->database->last_error !== '' || ! is_array($rows)) {
            throw InvalidAgentDefinitionException::unreadableAgent('*');
        }

        $agents = [];

        foreach ($rows as $row) {
            try {
                $agents[(string) $row['id']] = $this->read((string) $row['id'], (string) $row['definition']);
            } catch (InvalidAgentDefinitionException) {
                $agents[(string) $row['id']] = null;
            }
        }

        return $agents;
    }

    /**
     * {@inheritDoc}
     */
    public function find(string $id): ?AuthoredAgent
    {
        $stored = $this->database->get_var($this->database->prepare('SELECT definition FROM %i WHERE id = %s', $this->table(), $id));

        if ($this->database->last_error !== '') {
            throw InvalidAgentDefinitionException::unreadableAgent($id);
        }

        return $stored === null ? null : $this->read($id, $stored);
    }

    /**
     * {@inheritDoc}
     */
    public function add(AuthoredAgent $agent, int $userId): void
    {
        if ($this->database->insert($this->table(), $this->row($agent, $userId)) === false) {
            throw InvalidAgentDefinitionException::unreadableAgent($agent->id);
        }
    }

    /**
     * {@inheritDoc}
     */
    public function update(AuthoredAgent $agent, int $userId): void
    {
        if ($this->database->update($this->table(), $this->row($agent, $userId), ['id' => $agent->id]) === false) {
            throw InvalidAgentDefinitionException::unreadableAgent($agent->id);
        }
    }

    /**
     * {@inheritDoc}
     */
    public function delete(string $id): void
    {
        if ($this->database->delete($this->table(), ['id' => $id]) === false) {
            throw InvalidAgentDefinitionException::unreadableAgent($id);
        }
    }

    private function table(): string
    {
        return (new AgentSchema($this->database))->table();
    }

    /**
     * @return array<string, int|string>
     */
    private function row(AuthoredAgent $agent, int $userId): array
    {
        return [
            'id' => $agent->id,
            'definition' => Json::encode([
                'label' => $agent->label,
                'instructions' => $agent->instructions,
                'abilities' => $agent->abilities,
                'tier' => $agent->tier->value,
                'sensitivity' => $agent->sensitivity->value,
                'run' => $agent->perRun?->micros,
                'month' => $agent->perMonth?->micros,
                'schedule' => $agent->schedule,
            ]),
            'updated_by' => $userId,
            'updated_at' => gmdate('Y-m-d H:i:s'),
        ];
    }

    private function read(string $id, string $stored): AuthoredAgent
    {
        $data = json_decode($stored, true);
        $data = is_array($data) ? $data : [];
        $money = static fn (mixed $micros): ?Money => is_int($micros) && $micros >= 0 ? Money::micros($micros) : null;

        try {
            $abilities = (array) ($data['abilities'] ?? []);

            return new AuthoredAgent(
                $id,
                (string) ($data['label'] ?? ''),
                (string) ($data['instructions'] ?? ''),
                array_values(array_filter($abilities, is_string(...))),
                ModelTier::from((string) ($data['tier'] ?? '')),
                DataSensitivity::from((string) ($data['sensitivity'] ?? '')),
                $money($data['run'] ?? null),
                $money($data['month'] ?? null),
                (string) ($data['schedule'] ?? ''),
            );
        } catch (Throwable) {
            throw InvalidAgentDefinitionException::unreadableAgent($id);
        }
    }
}
