<?php

declare(strict_types=1);

use Pollora\Adi\Domain\Agent\DataSensitivity;
use Pollora\Adi\Domain\Agent\ModelTier;
use Pollora\Adi\Domain\Agent\TaskProfile;
use Pollora\Adi\Domain\Exception\InvalidRoutingException;
use Pollora\Adi\Infrastructure\Routing\ConfiguredModelRouter;

function routed(ConfiguredModelRouter $router, DataSensitivity $sensitivity, ModelTier $tier = ModelTier::Standard): array
{
    return array_map(
        static fn ($model): string => $model->provider.'/'.$model->model,
        $router->candidates(new TaskProfile($tier, $sensitivity)),
    );
}

it('gives the models of the tier, in order, to the providers the data may reach', function (): void {
    $router = new ConfiguredModelRouter(
        ['standard' => ['alpha/one', 'beta/two/preview']],
        ['internal' => ['beta']],
    );

    expect(routed($router, DataSensitivity::Public))->toBe(['alpha/one', 'beta/two/preview'])
        ->and(routed($router, DataSensitivity::Internal))->toBe(['beta/two/preview'])
        ->and(routed($router, DataSensitivity::Public, ModelTier::Expert))->toBe([]);
});

it('sends personal data nowhere until providers are listed for it', function (): void {
    $tiers = ['standard' => ['alpha/one']];

    expect(routed(new ConfiguredModelRouter($tiers), DataSensitivity::Personal))->toBe([])
        ->and(routed(new ConfiguredModelRouter($tiers, ['personal' => ['alpha']]), DataSensitivity::Personal))->toBe(['alpha/one']);
});

it('refuses a configuration that does not mean what it says', function (array $tiers, array $providers): void {
    expect(fn () => new ConfiguredModelRouter($tiers, $providers))->toThrow(InvalidRoutingException::class);
})->with([
    'an unknown tier' => [['standrad' => ['alpha/one']], []],
    'an unknown sensitivity' => [[], ['intrenal' => ['alpha']]],
    'a model without a provider' => [['standard' => ['one']], []],
    'a provider without a model' => [['standard' => ['alpha/']], []],
]);
