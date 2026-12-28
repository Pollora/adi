<?php

declare(strict_types=1);

namespace Pollora\Adi\Infrastructure\Routing;

use Pollora\Adi\Domain\Agent\DataSensitivity;
use Pollora\Adi\Domain\Agent\TaskProfile;
use Pollora\Adi\Domain\Model\ModelRef;
use Pollora\Adi\Domain\Port\ModelRouter;

/**
 * Routes from the configuration of the site: the models of each tier, and the
 * providers each kind of data may be sent to.
 *
 * Personal data goes nowhere until providers are listed for it.
 */
final readonly class ConfiguredModelRouter implements ModelRouter
{
    /**
     * @param  array<string, list<string>>  $tiers  Models of each tier, as `provider/model`, in order of preference.
     * @param  array<string, list<string>>  $providers  Providers allowed for a sensitivity. A sensitivity
     *                                                  left out allows any, except personal data.
     */
    public function __construct(private array $tiers, private array $providers = []) {}

    /**
     * {@inheritDoc}
     */
    public function candidates(TaskProfile $profile): array
    {
        $allowed = $this->providers[$profile->sensitivity->value]
            ?? ($profile->sensitivity === DataSensitivity::Personal ? [] : null);
        $models = [];

        foreach ($this->tiers[$profile->tier->value] ?? [] as $name) {
            [$provider, $model] = array_pad(explode('/', $name, 2), 2, '');

            if ($model !== '' && ($allowed === null || in_array($provider, $allowed, true))) {
                $models[] = new ModelRef($provider, $model);
            }
        }

        return $models;
    }
}
