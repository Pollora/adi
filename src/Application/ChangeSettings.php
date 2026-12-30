<?php

declare(strict_types=1);

namespace Pollora\Adi\Application;

use Pollora\Adi\AgentRegistry;
use Pollora\Adi\Domain\Agent\AdminField;
use Pollora\Adi\Domain\Agent\AgentSettings;
use Pollora\Adi\Domain\Agent\ApprovalRequirement;
use Pollora\Adi\Domain\Exception\AgentNotFoundException;
use Pollora\Adi\Domain\Exception\InvalidAgentDefinitionException;
use Pollora\Adi\Domain\Money;
use Pollora\Adi\Domain\Port\SettingsStore;

/**
 * Changes what the admin may change on an agent declared in code. The caller has
 * checked that this person may.
 */
final readonly class ChangeSettings
{
    public function __construct(
        private AgentRegistry $agents,
        private SettingsStore $settings,
    ) {}

    /**
     * Only the fields named change; null gives one back to the code.
     *
     * @param  array<value-of<AdminField>, bool|string|array{perRun: Money|null, perMonth: Money|null}|ApprovalRequirement|null>  $changes
     * @param  bool  $mayReplaceUnreadable  Start over when what was kept cannot be read. Only for who may change every field: it drops them all.
     *
     * @throws AgentNotFoundException
     * @throws InvalidAgentDefinitionException When a field is locked, or the agent could not run safely with these settings.
     */
    public function change(string $agentId, array $changes, int $userId, bool $mayReplaceUnreadable = false): AgentSettings
    {
        $agent = $this->agents->declared($agentId);

        try {
            $settings = $this->settings->of($agentId);
        } catch (InvalidAgentDefinitionException $error) {
            $settings = $mayReplaceUnreadable ? new AgentSettings : throw $error;
        }

        foreach ($changes as $name => $value) {
            $field = AdminField::from($name);

            // Giving back to the code is always right, even for a field locked since.
            if ($value !== null && ! $agent->isAdminEditable($field)) {
                throw InvalidAgentDefinitionException::lockedSetting($agentId, $name);
            }

            $settings = $settings->with($field, $value);
        }

        // Built once before it is kept: nothing that could not run is saved.
        $settings->apply($agent);
        $this->settings->save($agentId, $settings, $userId);

        return $settings;
    }
}
