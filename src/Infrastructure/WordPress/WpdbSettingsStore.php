<?php

declare(strict_types=1);

namespace Pollora\Adi\Infrastructure\WordPress;

use DateTimeImmutable;
use DateTimeZone;
use Pollora\Adi\Domain\Agent\AgentSettings;
use Pollora\Adi\Domain\Agent\ApprovalRequirement;
use Pollora\Adi\Domain\Exception\InvalidAgentDefinitionException;
use Pollora\Adi\Domain\Money;
use Pollora\Adi\Domain\Port\SettingsStore;
use wpdb;

/**
 * One option per agent. Read from the database each time and past the object cache:
 * an agent switched off stays off for a process already at work, and a database that
 * does not answer is not taken for "nothing was changed".
 */
final readonly class WpdbSettingsStore implements SettingsStore
{
    public const string PREFIX = 'adi_agent_settings:';

    public function __construct(private wpdb $database) {}

    /**
     * {@inheritDoc}
     */
    public function of(string $agentId): AgentSettings
    {
        $stored = $this->database->get_var($this->database->prepare(
            'SELECT option_value FROM %i WHERE option_name = %s',
            $this->database->options,
            self::PREFIX.$agentId,
        ));

        if ($this->database->last_error !== '') {
            throw InvalidAgentDefinitionException::unreadableSettings($agentId);
        }

        if ($stored === null) {
            return new AgentSettings;
        }

        $data = json_decode($stored, true);

        if (! is_array($data)) {
            throw InvalidAgentDefinitionException::unreadableSettings($agentId);
        }

        $enabled = $data['enabled'] ?? null;
        $schedule = $data['schedule'] ?? null;
        $budget = $data['budget'] ?? null;
        $approval = $data['approval'] ?? null;
        $asked = is_string($approval) ? ApprovalRequirement::tryFrom($approval) : null;

        if (($enabled !== null && ! is_bool($enabled)) || ($schedule !== null && ! is_string($schedule))
            || ($budget !== null && ! is_array($budget)) || ($approval !== null && $asked === null)) {
            throw InvalidAgentDefinitionException::unreadableSettings($agentId);
        }

        return new AgentSettings(
            $enabled,
            $schedule,
            $budget === null ? null : ['perRun' => $this->money($agentId, $budget, 'run'), 'perMonth' => $this->money($agentId, $budget, 'month')],
            $asked,
        );
    }

    /**
     * {@inheritDoc}
     */
    public function save(string $agentId, AgentSettings $settings, int $userId): void
    {
        $name = self::PREFIX.$agentId;

        $written = $settings->isEmpty()
            ? $this->database->delete($this->database->options, ['option_name' => $name])
            : $this->database->replace($this->database->options, ['option_name' => $name, 'autoload' => 'off', 'option_value' => Json::encode(array_filter([
                'enabled' => $settings->enabled,
                'schedule' => $settings->schedule,
                'budget' => $settings->budget === null ? null : ['run' => $settings->budget['perRun']?->micros, 'month' => $settings->budget['perMonth']?->micros],
                'approval' => $settings->approval?->value,
            ], static fn (mixed $value): bool => $value !== null) + [
                'by' => $userId,
                'at' => (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format(DATE_ATOM),
            ])]);

        if ($written === false) {
            throw InvalidAgentDefinitionException::unreadableSettings($agentId);
        }
    }

    /**
     * @param  array<array-key, mixed>  $budget
     */
    private function money(string $agentId, array $budget, string $key): ?Money
    {
        $micros = $budget[$key] ?? null;

        if ($micros !== null && (! is_int($micros) || $micros < 0)) {
            throw InvalidAgentDefinitionException::unreadableSettings($agentId);
        }

        return $micros === null ? null : Money::micros($micros);
    }
}
