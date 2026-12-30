<?php

declare(strict_types=1);

namespace Pollora\Adi\Infrastructure\Routing;

use Pollora\Adi\Application\EffectiveSettings;
use Pollora\Adi\Domain\Agent\TaskProfile;
use Pollora\Adi\Domain\Exception\InvalidRoutingException;
use Pollora\Adi\Domain\Port\ModelRouter;

/**
 * Routes by the settings in force. Settings that are refused use no model, so that a
 * run ends with its reason.
 */
final readonly class SettingsModelRouter implements ModelRouter
{
    public function __construct(private EffectiveSettings $settings) {}

    /**
     * Every model of every tier, once: what the site may call.
     *
     * @return list<string>
     */
    public function models(): array
    {
        return $this->router()->models();
    }

    /**
     * {@inheritDoc}
     */
    public function candidates(TaskProfile $profile): array
    {
        return $this->router()->candidates($profile);
    }

    private function router(): ConfiguredModelRouter
    {
        try {
            return new ConfiguredModelRouter($this->settings->tiers(), $this->settings->providers());
        } catch (InvalidRoutingException $error) {
            error_log('adi: the model settings are refused: '.$error->getMessage());

            return new ConfiguredModelRouter([]);
        }
    }
}
