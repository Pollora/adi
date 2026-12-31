<?php

declare(strict_types=1);

namespace Pollora\Adi\Infrastructure\Routing;

use Pollora\Adi\Domain\Agent\DataSensitivity;
use Pollora\Adi\Domain\Agent\ModelTier;
use Pollora\Adi\Domain\Agent\TaskProfile;
use Pollora\Adi\Domain\Exception\InvalidRoutingException;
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
     *
     * @throws InvalidRoutingException
     */
    public function __construct(private array $tiers, private array $providers = [])
    {
        foreach ($tiers as $tier => $models) {
            ModelTier::tryFrom($tier) ?? throw InvalidRoutingException::unknownKey('tier', $tier);

            foreach ($models as $name) {
                if (preg_match('#^[^/]+/.+\z#', $name) !== 1) {
                    throw InvalidRoutingException::malformedModel($name);
                }
            }
        }

        foreach (array_keys($providers) as $sensitivity) {
            DataSensitivity::tryFrom($sensitivity) ?? throw InvalidRoutingException::unknownKey('sensitivity', $sensitivity);
        }
    }

    /**
     * Every task on this one model, such as to measure it. The providers a sensitivity
     * allows still apply.
     *
     * @param  array<string, list<string>>  $providers  See the constructor.
     *
     * @throws InvalidRoutingException
     */
    public static function only(ModelRef $model, array $providers = []): self
    {
        $name = $model->provider.'/'.$model->model;

        return new self(array_fill_keys(array_map(static fn (ModelTier $case): string => $case->value, ModelTier::cases()), [$name]), $providers);
    }

    /**
     * Every model of every tier, once: what the site may call.
     *
     * @return list<string>
     */
    public function models(): array
    {
        return array_values(array_unique(array_merge([], ...array_values($this->tiers))));
    }

    /**
     * {@inheritDoc}
     */
    public function candidates(TaskProfile $profile): array
    {
        $allowed = $this->providers[$profile->sensitivity->value]
            ?? ($profile->sensitivity === DataSensitivity::Personal ? [] : null);
        $models = [];

        foreach ($this->tiers[$profile->tier->value] ?? [] as $name) {
            [$provider, $model] = explode('/', $name, 2);

            if ($allowed === null || in_array($provider, $allowed, true)) {
                $models[] = new ModelRef($provider, $model);
            }
        }

        return $models;
    }
}
