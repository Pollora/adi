<?php

declare(strict_types=1);

namespace Pollora\Adi\Infrastructure\WordPress;

use Closure;
use Pollora\Adi\AgentRegistry;
use Pollora\Adi\Application\AuthorAgents;
use Pollora\Adi\Application\ExportAgent;
use Pollora\Adi\Domain\Access\Capability;
use Pollora\Adi\Domain\Agent\DataSensitivity;
use Pollora\Adi\Domain\Agent\ModelTier;
use Pollora\Adi\Domain\Exception\AuthoringException;
use Pollora\Adi\Domain\Exception\InvalidAgentDefinitionException;
use Pollora\Adi\Domain\Money;
use Pollora\Adi\Domain\Port\AbilityCatalog;
use Pollora\Adi\Domain\Port\AuthoredAgentStore;
use Pollora\Adi\Domain\Tool\OfferedAbility;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * `adi/v1/authoring`: the agents created in the admin, for those who manage agents.
 * Their caps are set only by who also holds adi_manage_budgets.
 */
final readonly class RestAuthoring
{
    private const int MAX_MICROS = 1_000_000_000_000;

    private RestRoute $route;

    /**
     * @param  Closure(): AuthorAgents  $author
     * @param  Closure(): AuthoredAgentStore  $store
     * @param  Closure(): AbilityCatalog  $abilities
     * @param  bool  $applicationPasswordsMayDecide  Let an integration create agents.
     */
    public function __construct(
        private AgentRegistry $agents,
        private Closure $author,
        private Closure $store,
        private Closure $abilities,
        private AgentAccount $account = new AgentAccount,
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
        $one = '/authoring/agents/(?P<id>'.RestRoute::AGENT.')';
        $amount = ['type' => ['integer', 'null'], 'minimum' => 0, 'maximum' => self::MAX_MICROS];
        $draft = [
            'label' => ['type' => 'string', 'required' => true, 'minLength' => 1, 'maxLength' => 100],
            'instructions' => ['type' => 'string', 'required' => true, 'minLength' => 1, 'maxLength' => 20000],
            'abilities' => ['type' => 'array', 'required' => true, 'minItems' => 1, 'maxItems' => 50, 'items' => ['type' => 'string', 'maxLength' => 191]],
            'tier' => ['type' => 'string', 'required' => true, 'enum' => array_map(static fn (ModelTier $case): string => $case->value, ModelTier::cases())],
            'sensitivity' => ['type' => 'string', 'required' => true, 'enum' => array_map(static fn (DataSensitivity $case): string => $case->value, DataSensitivity::cases())],
            'per_run_micros' => $amount,
            'per_month_micros' => $amount,
            'schedule' => ['type' => 'string', 'maxLength' => 64, 'default' => ''],
        ];

        $this->route->add(WP_REST_Server::READABLE, '/authoring', Capability::ManageAgents, $this->read(...));
        $this->route->add(WP_REST_Server::READABLE, $one, Capability::ManageAgents, $this->agent(...));
        $this->route->add(WP_REST_Server::CREATABLE, '/authoring/agents', Capability::ManageAgents, fn (WP_REST_Request $request): WP_REST_Response|WP_Error => $this->save($request, null), $draft, $this->personOnly(...));
        $this->route->add(WP_REST_Server::CREATABLE, $one, Capability::ManageAgents, fn (WP_REST_Request $request): WP_REST_Response|WP_Error => $this->save($request, (string) $request['id']), $draft, $this->personOnly(...));
        $this->route->add(WP_REST_Server::DELETABLE, $one, Capability::ManageAgents, $this->delete(...), [], $this->personOnly(...));
    }

    private function personOnly(): true|WP_Error
    {
        return $this->applicationPasswordsMayDecide || rest_get_authenticated_app_password() === null
            ? true
            : new WP_Error('adi_person_required', 'This is decided by a person signed in to the site, not with an application password.', ['status' => 403]);
    }

    private function read(): WP_REST_Response
    {
        return new WP_REST_Response([
            'allowed' => ($this->author)()->allowed(),
            'abilities' => array_map(static fn (OfferedAbility $one): array => [
                'name' => $one->name,
                'label' => $one->label,
                'description' => $one->description,
                'writes' => $one->writes,
                'capabilities' => $one->capabilities,
            ], ($this->abilities)()->offered()),
            'shadowed' => $this->agents->shadowed(),
        ]);
    }

    /**
     * What an agent of the admin was given, and the PHP that declares it.
     *
     * @param  WP_REST_Request<array<string, mixed>>  $request
     */
    private function agent(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $id = (string) $request['id'];
        $stored = $this->agents->isAuthored($id) ? ($this->store)()->find($id) : null;

        if ($stored === null) {
            return RestRoute::notFound('No such agent was created in the admin.');
        }

        $offered = array_column(array_map(static fn (OfferedAbility $one): array => [$one->name, $one->capabilities], ($this->abilities)()->offered()), 1, 0);
        $capabilities = array_values(array_unique(array_merge([], ...array_map(static fn (string $name): array => $offered[$name] ?? [], $stored->abilities))));

        return new WP_REST_Response([
            'id' => $id,
            'label' => $stored->label,
            'instructions' => $stored->instructions,
            'abilities' => $stored->abilities,
            'tier' => $stored->tier->value,
            'sensitivity' => $stored->sensitivity->value,
            'per_run_micros' => $stored->perRun?->micros,
            'per_month_micros' => $stored->perMonth?->micros,
            'schedule' => $stored->schedule,
            'php' => ExportAgent::php($this->agents->declared($id), $capabilities),
        ]);
    }

    /**
     * @param  WP_REST_Request<array<string, mixed>>  $request
     */
    private function save(WP_REST_Request $request, ?string $id): WP_REST_Response|WP_Error
    {
        $schedule = (string) $request['schedule'];

        if ($schedule !== '' && ! isset(wp_get_schedules()[$schedule])) {
            return new WP_Error('adi_agent_refused', 'This recurrence is not one WordPress knows.', ['status' => 400]);
        }

        $user = get_current_user_id();
        $mayBudget = $this->account->may($user, Capability::ManageBudgets);

        if ($mayBudget && $request['per_month_micros'] === null) {
            return new WP_Error('adi_agent_refused', 'An agent needs a monthly limit.', ['status' => 400]);
        }

        $money = static fn (mixed $micros): ?Money => $micros === null ? null : Money::micros((int) $micros);
        $draft = [
            'label' => (string) $request['label'],
            'instructions' => (string) $request['instructions'],
            'abilities' => array_values(array_map(strval(...), (array) $request['abilities'])),
            'tier' => ModelTier::from((string) $request['tier']),
            'sensitivity' => DataSensitivity::from((string) $request['sensitivity']),
            'per_run' => $money($request['per_run_micros']),
            'per_month' => $money($request['per_month_micros']),
            'schedule' => $schedule,
        ];

        try {
            $author = ($this->author)();
            $agent = $id === null ? $author->create($draft, $user, $mayBudget) : $author->update($id, $draft, $user, $mayBudget);
        } catch (AuthoringException|InvalidAgentDefinitionException $error) {
            return new WP_Error('adi_agent_refused', $error->getMessage(), ['status' => 400]);
        }

        return new WP_REST_Response(['id' => $agent->id]);
    }

    /**
     * @param  WP_REST_Request<array<string, mixed>>  $request
     */
    private function delete(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        try {
            ($this->author)()->delete((string) $request['id'], get_current_user_id());
        } catch (AuthoringException $error) {
            return RestRoute::notFound($error->getMessage());
        }

        return new WP_REST_Response(['deleted' => true]);
    }
}
