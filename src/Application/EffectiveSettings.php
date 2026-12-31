<?php

declare(strict_types=1);

namespace Pollora\Adi\Application;

use Pollora\Adi\Domain\Exception\InvalidSiteSettingsException;
use Pollora\Adi\Domain\Port\SiteSettingsStore;
use Pollora\Adi\Domain\Run\Retention;
use Pollora\Adi\Domain\Settings\SiteSettings;

/**
 * The models, providers and retention in force: what the code sets, then what the
 * admin saved. Saved settings that cannot be read use no model, keep no content and
 * erase none.
 */
final class EffectiveSettings
{
    private ?SiteSettings $saved = null;

    private bool $read = false;

    /**
     * @param  array<string, list<string>>  $codeTiers  Tiers the code sets.
     * @param  array<string, list<string>>  $codeProviders  Sensitivities the code sets.
     */
    public function __construct(
        private readonly SiteSettingsStore $store,
        private readonly array $codeTiers = [],
        private readonly array $codeProviders = [],
        private readonly ?Retention $codeRetention = null,
    ) {}

    /**
     * What the admin saved, read once; null when it cannot be read.
     */
    public function saved(): ?SiteSettings
    {
        if (! $this->read) {
            try {
                $this->saved = $this->store->read();
            } catch (InvalidSiteSettingsException) {
                $this->saved = null;
            }

            $this->read = true;
        }

        return $this->saved;
    }

    /**
     * @return array<string, list<string>>
     */
    public function tiers(): array
    {
        $saved = $this->saved();

        return $saved instanceof SiteSettings ? $this->codeTiers + $saved->tiers : [];
    }

    /**
     * @return array<string, list<string>>
     */
    public function providers(): array
    {
        return $this->codeProviders + ($this->saved()->providers ?? []);
    }

    /**
     * How long content is kept. Redacted when the saved settings cannot be read.
     */
    public function retention(): Retention
    {
        return $this->retentionToPurge() ?? new Retention(redacted: true);
    }

    /**
     * What a purge may go by; null when it is not known, and nothing is then erased.
     */
    public function retentionToPurge(): ?Retention
    {
        if ($this->codeRetention instanceof Retention) {
            return $this->codeRetention;
        }

        $saved = $this->saved();

        return $saved instanceof SiteSettings ? $saved->retention ?? new Retention : null;
    }

    /**
     * Domains agents may link to besides that of the site; none when the saved
     * settings cannot be read.
     *
     * @return list<string>
     */
    public function linkDomains(): array
    {
        return $this->saved()->linkDomains ?? [];
    }

    public function tierSetInCode(string $tier): bool
    {
        return array_key_exists($tier, $this->codeTiers);
    }

    public function providersSetInCode(string $sensitivity): bool
    {
        return array_key_exists($sensitivity, $this->codeProviders);
    }

    public function retentionSetInCode(): bool
    {
        return $this->codeRetention instanceof Retention;
    }
}
