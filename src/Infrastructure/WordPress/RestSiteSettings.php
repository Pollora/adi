<?php

declare(strict_types=1);

namespace Pollora\Adi\Infrastructure\WordPress;

use Closure;
use Pollora\Adi\AgentRegistry;
use Pollora\Adi\Application\ChangeSiteSettings;
use Pollora\Adi\Application\EffectiveSettings;
use Pollora\Adi\Domain\Access\Capability;
use Pollora\Adi\Domain\Agent\DataSensitivity;
use Pollora\Adi\Domain\Agent\ModelTier;
use Pollora\Adi\Domain\Exception\InvalidAgentDefinitionException;
use Pollora\Adi\Domain\Exception\InvalidSiteSettingsException;
use Pollora\Adi\Domain\Run\Retention;
use Pollora\Adi\Domain\Settings\SiteSettings;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * `adi/v1/settings`: the models of each tier, the providers of each kind of data and
 * how long content is kept, for those who manage agents.
 */
final readonly class RestSiteSettings
{
    private const int MAX_DAYS = 3650;

    private RestRoute $route;

    /**
     * @param  Closure(): EffectiveSettings  $settings
     * @param  Closure(): ChangeSiteSettings  $change
     * @param  Closure(): list<array{id: string, name: string, models: list<array{id: string, name: string}>|null}>  $providers  Those set up
     *                                                                                                                           on the site, as AiClientModelGateway::providers() lists them.
     * @param  bool  $applicationPasswordsMayDecide  Let an integration change settings.
     */
    public function __construct(
        private AgentRegistry $agents,
        private Closure $settings,
        private Closure $change,
        private Closure $providers,
        AgentAccount $account = new AgentAccount,
        private bool $applicationPasswordsMayDecide = false,
    ) {
        $this->route = new RestRoute($account);
    }

    /**
     * Call once when your code boots.
     */
    public function register(): void
    {
        $this->route->onInit($this->routes(...));
    }

    private function routes(): void
    {
        $this->route->add(WP_REST_Server::READABLE, '/settings', Capability::ManageAgents, $this->read(...));

        $names = ['type' => ['array', 'null'], 'maxItems' => 20, 'items' => ['type' => 'string', 'maxLength' => 191]];
        $days = ['type' => 'integer', 'required' => true, 'minimum' => 0, 'maximum' => self::MAX_DAYS];

        $this->route->add(WP_REST_Server::CREATABLE, '/settings', Capability::ManageAgents, $this->write(...), [
            'tiers' => ['type' => 'object', 'additionalProperties' => false, 'properties' => $this->keyed(ModelTier::cases(), $names)],
            'providers' => ['type' => 'object', 'additionalProperties' => false, 'properties' => $this->keyed(DataSensitivity::cases(), $names)],
            'retention' => ['type' => ['object', 'null'], 'additionalProperties' => false, 'properties' => [
                'days' => $days,
                'redacted' => ['type' => 'boolean', 'required' => true],
                'changeset_days' => $days,
                'pending_days' => ['minimum' => 1] + $days,
            ]],
            'link_domains' => ['type' => 'array', 'maxItems' => 100, 'items' => ['type' => 'string', 'maxLength' => 191]],
            'start_over' => ['type' => 'boolean', 'default' => false],
        ], $this->personOnly(...));
    }

    /**
     * @param  list<ModelTier|DataSensitivity>  $cases
     * @param  array<string, mixed>  $schema
     * @return array<string, array<string, mixed>>
     */
    private function keyed(array $cases, array $schema): array
    {
        return array_fill_keys(array_map(static fn (ModelTier|DataSensitivity $case): string => $case->value, $cases), $schema);
    }

    private function personOnly(): true|WP_Error
    {
        return $this->applicationPasswordsMayDecide || rest_get_authenticated_app_password() === null
            ? true
            : new WP_Error('adi_person_required', 'This is decided by a person signed in to the site, not with an application password.', ['status' => 403]);
    }

    /**
     * @param  WP_REST_Request<array<string, mixed>>  $request
     */
    private function write(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $changes = [];

        foreach (['tiers', 'providers'] as $key) {
            if ($request->has_param($key)) {
                $changes[$key] = array_map(
                    static fn (mixed $names): ?array => $names === null ? null : array_values(array_map(strval(...), (array) $names)),
                    (array) $request[$key],
                );
            }
        }

        if ($request->has_param('retention')) {
            $given = $request['retention'];
            $changes['retention'] = $given === null ? null : new Retention((int) $given['days'], (bool) $given['redacted'], (int) $given['changeset_days'], (int) $given['pending_days']);
        }

        if ($request->has_param('link_domains')) {
            $changes['link_domains'] = array_values(array_map(strval(...), (array) $request['link_domains']));
        }

        try {
            ($this->change)()->change($changes, get_current_user_id(), startOver: $request['start_over'] === true);
        } catch (InvalidSiteSettingsException $error) {
            return new WP_Error('adi_settings_refused', $error->getMessage(), ['status' => 400]);
        }

        return $this->read();
    }

    private function read(): WP_REST_Response
    {
        $settings = ($this->settings)();
        $saved = $settings->saved();
        $tiers = $settings->tiers();
        $providers = $settings->providers();
        $retention = $settings->retention();
        $routing = [];
        $sensitivities = [];

        foreach (ModelTier::cases() as $tier) {
            $routing[$tier->value] = [
                'models' => $tiers[$tier->value] ?? [],
                'source' => $settings->tierSetInCode($tier->value) ? 'code' : (isset($saved->tiers[$tier->value]) ? 'admin' : 'none'),
            ];
        }

        foreach (DataSensitivity::cases() as $sensitivity) {
            $sensitivities[$sensitivity->value] = [
                // Null: nothing is set, which allows any provider, except for personal data.
                'providers' => $providers[$sensitivity->value] ?? null,
                'source' => $settings->providersSetInCode($sensitivity->value) ? 'code' : (isset($saved->providers[$sensitivity->value]) ? 'admin' : 'none'),
            ];
        }

        return new WP_REST_Response([
            'unreadable' => ! $saved instanceof SiteSettings,
            'tiers' => $routing,
            'sensitivities' => $sensitivities,
            'retention' => [
                'days' => $retention->days,
                'redacted' => $retention->redacted,
                'changeset_days' => $retention->changesetDays,
                'pending_days' => $retention->pendingDays,
                'source' => $settings->retentionSetInCode() ? 'code' : ($saved?->retention instanceof Retention ? 'admin' : 'none'),
            ],
            'link_domains' => $settings->linkDomains(),
            'providers' => ($this->providers)(),
            'agents' => $this->agents(),
        ]);
    }

    /**
     * What each agent asks of a model. One declared wrong asks nothing: it does not run.
     *
     * @return list<array{id: string, label: string, tier: string, sensitivity: string}>
     */
    private function agents(): array
    {
        $agents = [];

        foreach ($this->agents->ids() as $id) {
            try {
                $agent = $this->agents->get($id);
            } catch (InvalidAgentDefinitionException) {
                continue;
            }

            $agents[] = ['id' => $id, 'label' => $agent->label, 'tier' => $agent->profile->tier->value, 'sensitivity' => $agent->profile->sensitivity->value];
        }

        return $agents;
    }
}
