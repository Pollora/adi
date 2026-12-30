<?php

declare(strict_types=1);

namespace Pollora\Adi\Application;

use Pollora\Adi\Domain\Agent\DataSensitivity;
use Pollora\Adi\Domain\Agent\ModelTier;
use Pollora\Adi\Domain\Exception\InvalidSiteSettingsException;
use Pollora\Adi\Domain\Port\SiteSettingsStore;
use Pollora\Adi\Domain\Run\Retention;
use Pollora\Adi\Domain\Settings\SiteSettings;

/**
 * Changes the models, providers and retention the admin may set. The caller has
 * checked that this person may.
 */
final readonly class ChangeSiteSettings
{
    public function __construct(
        private EffectiveSettings $settings,
        private SiteSettingsStore $store,
    ) {}

    /**
     * Only what is named changes; null removes what the admin had set.
     *
     * @param  array{tiers?: array<string, list<string>|null>, providers?: array<string, list<string>|null>, retention?: Retention|null}  $changes
     * @param  bool  $startOver  Replace saved settings that cannot be read.
     *
     * @throws InvalidSiteSettingsException When the code sets the value, or it is not one.
     */
    public function change(array $changes, int $userId, bool $startOver = false): SiteSettings
    {
        try {
            $saved = $this->store->read();
        } catch (InvalidSiteSettingsException $error) {
            $saved = $startOver ? new SiteSettings : throw $error;
        }

        $tiers = $saved->tiers;
        $providers = $saved->providers;
        $retention = $saved->retention;

        foreach ($changes['tiers'] ?? [] as $tier => $models) {
            ModelTier::tryFrom($tier) ?? throw InvalidSiteSettingsException::unknown('tier', $tier);

            if ($this->settings->tierSetInCode($tier)) {
                throw InvalidSiteSettingsException::setInCode($tier.' tier');
            }

            foreach ($models ?? [] as $name) {
                if (preg_match('#^[^/]+/.+\z#', $name) !== 1) {
                    throw InvalidSiteSettingsException::unknown('provider/model name', $name);
                }
            }

            // A tier with no model is a tier that is not set.
            if ($models === null || $models === []) {
                unset($tiers[$tier]);
            } else {
                $tiers[$tier] = array_values(array_unique($models));
            }
        }

        foreach ($changes['providers'] ?? [] as $sensitivity => $allowed) {
            DataSensitivity::tryFrom($sensitivity) ?? throw InvalidSiteSettingsException::unknown('data sensitivity', $sensitivity);

            if ($this->settings->providersSetInCode($sensitivity)) {
                throw InvalidSiteSettingsException::setInCode('list of providers of '.$sensitivity.' data');
            }

            if ($allowed === null) {
                unset($providers[$sensitivity]);
            } else {
                $providers[$sensitivity] = array_values(array_unique($allowed));
            }
        }

        if (array_key_exists('retention', $changes)) {
            if ($this->settings->retentionSetInCode()) {
                throw InvalidSiteSettingsException::setInCode('retention');
            }

            $retention = $changes['retention'];
        }

        $settings = new SiteSettings($tiers, $providers, $retention);
        $this->store->save($settings, $userId);

        return $settings;
    }
}
