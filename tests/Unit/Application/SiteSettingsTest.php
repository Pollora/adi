<?php

declare(strict_types=1);

use Pollora\Adi\Application\ChangeSiteSettings;
use Pollora\Adi\Application\EffectiveSettings;
use Pollora\Adi\Domain\Agent\DataSensitivity;
use Pollora\Adi\Domain\Agent\ModelTier;
use Pollora\Adi\Domain\Agent\TaskProfile;
use Pollora\Adi\Domain\Exception\InvalidSiteSettingsException;
use Pollora\Adi\Domain\Port\SiteSettingsStore;
use Pollora\Adi\Domain\Run\Retention;
use Pollora\Adi\Domain\Settings\SiteSettings;
use Pollora\Adi\Infrastructure\Routing\SettingsModelRouter;

function siteStore(SiteSettings $settings = new SiteSettings, bool $broken = false): SiteSettingsStore
{
    return new class($settings, $broken) implements SiteSettingsStore
    {
        public function __construct(public SiteSettings $settings, public bool $broken) {}

        public function read(): SiteSettings
        {
            return $this->broken ? throw InvalidSiteSettingsException::unreadable() : $this->settings;
        }

        public function save(SiteSettings $settings, int $userId): void
        {
            $this->settings = $settings;
            $this->broken = false;
        }
    };
}

/**
 * @return list<string>
 */
function siteRouted(EffectiveSettings $settings, DataSensitivity $sensitivity = DataSensitivity::Internal): array
{
    return array_map(
        static fn ($model): string => $model->provider.'/'.$model->model,
        (new SettingsModelRouter($settings))->candidates(new TaskProfile(ModelTier::Standard, $sensitivity)),
    );
}

it('routes by what was saved, and by what the code sets first', function (): void {
    $store = siteStore(new SiteSettings(['standard' => ['a/saved'], 'small' => ['a/small']]));

    expect(siteRouted(new EffectiveSettings($store)))->toBe(['a/saved'])
        ->and(siteRouted(new EffectiveSettings($store, ['standard' => ['b/code']])))->toBe(['b/code'])
        ->and((new SettingsModelRouter(new EffectiveSettings($store, ['standard' => ['b/code']])))->models())->toBe(['b/code', 'a/small']);
});

it('sends personal data nowhere until providers are listed, and tells none from not set', function (): void {
    $tiers = ['standard' => ['a/one']];

    expect(siteRouted(new EffectiveSettings(siteStore(new SiteSettings($tiers))), DataSensitivity::Personal))->toBe([])
        ->and(siteRouted(new EffectiveSettings(siteStore(new SiteSettings($tiers, ['personal' => ['a']]))), DataSensitivity::Personal))->toBe(['a/one'])
        ->and(siteRouted(new EffectiveSettings(siteStore(new SiteSettings($tiers, ['internal' => []])))))->toBe([]);
});

it('uses no model, keeps nothing and erases nothing when the settings cannot be read', function (): void {
    $settings = new EffectiveSettings(siteStore(broken: true), ['standard' => ['b/code']]);

    expect(siteRouted($settings))->toBe([])
        ->and($settings->retention()->redacted)->toBeTrue()
        ->and($settings->retentionToPurge())->toBeNull();
});

it('starts over only when asked to', function (): void {
    $store = siteStore(broken: true);
    $change = new ChangeSiteSettings(new EffectiveSettings($store), $store);

    expect(fn () => $change->change(['tiers' => ['standard' => ['a/one']]], 1))->toThrow(InvalidSiteSettingsException::class)
        ->and($change->change(['tiers' => ['standard' => ['a/one']]], 1, startOver: true)->tiers)->toBe(['standard' => ['a/one']]);
});

it('refuses to change what the code sets, or what is not a setting', function (array $changes): void {
    $store = siteStore();
    $settings = new EffectiveSettings($store, ['standard' => ['b/code']], ['personal' => []], new Retention(1));

    expect(fn () => (new ChangeSiteSettings($settings, $store))->change($changes, 1))->toThrow(InvalidSiteSettingsException::class);
})->with([
    'a tier of the code' => [['tiers' => ['standard' => ['a/one']]]],
    'providers of the code' => [['providers' => ['personal' => ['a']]]],
    'the retention of the code' => [['retention' => new Retention]],
    'an unknown tier' => [['tiers' => ['huge' => ['a/one']]]],
    'a name without a provider' => [['tiers' => ['small' => ['one']]]],
]);

it('removes what is set to null, and keeps the rest', function (): void {
    $store = siteStore(new SiteSettings(['small' => ['a/small'], 'expert' => ['a/big']], ['public' => ['a']], new Retention(3)));

    $saved = (new ChangeSiteSettings(new EffectiveSettings($store), $store))->change(['tiers' => ['expert' => []], 'providers' => ['public' => null]], 1);

    expect($saved->tiers)->toBe(['small' => ['a/small']])
        ->and($saved->providers)->toBe([])
        ->and($saved->retention?->days)->toBe(3);
});
