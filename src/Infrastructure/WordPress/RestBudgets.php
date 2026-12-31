<?php

declare(strict_types=1);

namespace Pollora\Adi\Infrastructure\WordPress;

use Closure;
use Pollora\Adi\AgentRegistry;
use Pollora\Adi\Application\ChangeBudgets;
use Pollora\Adi\Application\EffectiveBudgets;
use Pollora\Adi\Domain\Access\Capability;
use Pollora\Adi\Domain\Agent\AgentDefinition;
use Pollora\Adi\Domain\Budget\BudgetSettings;
use Pollora\Adi\Domain\Budget\Spending;
use Pollora\Adi\Domain\Exception\InvalidAgentDefinitionException;
use Pollora\Adi\Domain\Exception\InvalidBudgetSettingsException;
use Pollora\Adi\Domain\Model\ModelPrice;
use Pollora\Adi\Domain\Model\ModelRef;
use Pollora\Adi\Domain\Money;
use Pollora\Adi\Domain\Port\BudgetReader;
use Pollora\Adi\Domain\Port\DelegatedBudgetReader;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * `adi/v1/budgets`: the envelopes of the month, the caps and the prices. Both reading
 * and changing take adi_manage_budgets.
 */
final readonly class RestBudgets
{
    /** A million units of the budget currency: far above any real amount, far below an overflow. */
    private const int MAX_MICROS = 1_000_000_000_000;

    private RestRoute $route;

    /**
     * @param  Closure(): EffectiveBudgets  $budgets
     * @param  Closure(): BudgetReader  $ledger
     * @param  Closure(): ChangeBudgets  $change
     * @param  Closure(): list<string>  $models  The `provider/model` names the site routes to.
     * @param  bool  $applicationPasswordsMayDecide  Let an integration change budgets.
     */
    public function __construct(
        private AgentRegistry $agents,
        private Closure $budgets,
        private Closure $ledger,
        private Closure $change,
        private Closure $models,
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
        $this->route->add(WP_REST_Server::READABLE, '/budgets', Capability::ManageBudgets, $this->read(...));

        $amount = ['type' => 'integer', 'minimum' => 0, 'maximum' => self::MAX_MICROS];

        $this->route->add(WP_REST_Server::CREATABLE, '/budgets', Capability::ManageBudgets, $this->write(...), [
            'site_monthly_micros' => ['type' => ['integer', 'null'], 'minimum' => 0, 'maximum' => self::MAX_MICROS],
            'delegated_monthly_micros' => ['type' => ['integer', 'null'], 'minimum' => 0, 'maximum' => self::MAX_MICROS],
            'alert_percent' => ['type' => ['integer', 'null'], 'minimum' => 1, 'maximum' => 100],
            // A list, not a map: a model name holds characters a property name should not.
            'prices' => ['type' => 'array', 'maxItems' => 100, 'items' => [
                'type' => 'object',
                'additionalProperties' => false,
                'properties' => [
                    'model' => ['type' => 'string', 'required' => true, 'maxLength' => 191],
                    'remove' => ['type' => 'boolean'],
                    'input_micros' => $amount,
                    'output_micros' => $amount,
                    'cached_input_micros' => ['type' => ['integer', 'null'], 'minimum' => 0, 'maximum' => self::MAX_MICROS],
                ],
            ]],
        ], $this->personOnly(...));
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

        if ($request->has_param('site_monthly_micros')) {
            $micros = $request['site_monthly_micros'];
            $changes['site_monthly'] = $micros === null ? null : Money::micros((int) $micros);
        }

        if ($request->has_param('delegated_monthly_micros')) {
            $micros = $request['delegated_monthly_micros'];
            $changes['delegated_monthly'] = $micros === null ? null : Money::micros((int) $micros);
        }

        if ($request->has_param('alert_percent')) {
            $percent = $request['alert_percent'];
            $changes['alert_percent'] = $percent === null ? null : (int) $percent;
        }

        foreach ((array) $request['prices'] as $price) {
            $price = (array) $price;
            $name = (string) $price['model'];

            if (($price['remove'] ?? false) === true) {
                $changes['prices'][$name] = null;

                continue;
            }

            if (! isset($price['input_micros'], $price['output_micros'])) {
                return new WP_Error('adi_budget_refused', 'A price needs an input and an output amount.', ['status' => 400]);
            }

            $changes['prices'][$name] = new ModelPrice(
                Money::micros((int) $price['input_micros']),
                Money::micros((int) $price['output_micros']),
                isset($price['cached_input_micros']) ? Money::micros((int) $price['cached_input_micros']) : null,
            );
        }

        try {
            // Starting over drops the cap: only for a request that says what the cap is.
            // A read that failed for a moment would otherwise remove it unnoticed.
            ($this->change)()->change($changes, get_current_user_id(), startOver: array_key_exists('site_monthly', $changes));
        } catch (InvalidBudgetSettingsException $error) {
            return new WP_Error('adi_budget_refused', $error->getMessage(), ['status' => 400]);
        }

        return $this->read();
    }

    private function read(): WP_REST_Response
    {
        $budgets = ($this->budgets)();
        $ledger = ($this->ledger)();
        $saved = $budgets->saved();
        $code = $budgets->capSetInCode();
        $cap = $budgets->siteCap();

        return new WP_REST_Response([
            'unreadable' => ! $saved instanceof BudgetSettings,
            'alert_percent' => $budgets->alertPercent(),
            'site' => $this->spending($ledger->site(), $cap) + [
                'source' => $code instanceof Money ? 'code' : ($saved?->siteMonthly instanceof Money ? 'admin' : 'none'),
            ],
            // Absent with a ledger that keeps no envelope for that work.
            ...($ledger instanceof DelegatedBudgetReader ? ['delegated' => $this->spending($ledger->delegated(), $budgets->delegatedCap())] : []),
            'agents' => array_map(fn (string $id): array => $this->agent($id, $ledger), $this->agents->ids()),
            'models' => $this->prices($budgets, $saved),
        ]);
    }

    /**
     * @return array{id: string, label: string, valid: bool, month: array{spent_micros: int, reserved_micros: int, cap_micros: int|null}}
     */
    private function agent(string $id, BudgetReader $ledger): array
    {
        // An agent declared wrong still has what it spent; it has no cap to show.
        try {
            $agent = $this->agents->get($id);
        } catch (InvalidAgentDefinitionException) {
            $agent = null;
        }

        return [
            'id' => $id,
            'label' => $agent instanceof AgentDefinition ? $agent->label : $id,
            'valid' => $agent instanceof AgentDefinition,
            'month' => $this->spending($ledger->agent($id), $agent?->budget->perMonth),
        ];
    }

    /**
     * The models the site routes to, and those the admin priced, each with its price
     * or none: a model without one is not called.
     *
     * @return list<array{model: string, routed: bool, source: string, price: array{input_micros: int, output_micros: int, cached_input_micros: int|null}|null}>
     */
    private function prices(EffectiveBudgets $budgets, ?BudgetSettings $saved): array
    {
        $routed = ($this->models)();
        $names = array_values(array_unique([...$routed, ...array_keys($saved->prices ?? [])]));

        return array_map(function (string $name) use ($budgets, $routed): array {
            [$provider, $model] = explode('/', $name, 2) + [1 => ''];
            $reference = new ModelRef($provider, $model);
            $price = $budgets->priceOf($reference);

            return [
                'model' => $name,
                'routed' => in_array($name, $routed, true),
                'source' => $budgets->codePriceOf($reference) instanceof ModelPrice ? 'code' : ($price instanceof ModelPrice ? 'admin' : 'none'),
                'price' => $price instanceof ModelPrice ? [
                    'input_micros' => $price->input->micros,
                    'output_micros' => $price->output->micros,
                    'cached_input_micros' => $price->cachedInput?->micros,
                ] : null,
            ];
        }, $names);
    }

    /**
     * @return array{spent_micros: int, reserved_micros: int, cap_micros: int|null}
     */
    private function spending(Spending $spending, ?Money $cap): array
    {
        return ['spent_micros' => $spending->spent->micros, 'reserved_micros' => $spending->reserved->micros, 'cap_micros' => $cap?->micros];
    }
}
