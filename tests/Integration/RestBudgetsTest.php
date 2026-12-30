<?php

declare(strict_types=1);

use Pollora\Adi\AgentBuilder;
use Pollora\Adi\AgentRegistry;
use Pollora\Adi\Application\ChangeBudgets;
use Pollora\Adi\Application\EffectiveBudgets;
use Pollora\Adi\Domain\Access\Capability;
use Pollora\Adi\Domain\Agent\AgentBudget;
use Pollora\Adi\Domain\Agent\Trigger;
use Pollora\Adi\Domain\Exception\BudgetExceededException;
use Pollora\Adi\Domain\Model\ModelRef;
use Pollora\Adi\Domain\Money;
use Pollora\Adi\Domain\Run\IdempotencyKey;
use Pollora\Adi\Domain\Run\Run;
use Pollora\Adi\Infrastructure\Pricing\ConfiguredPricingSource;
use Pollora\Adi\Infrastructure\WordPress\Capabilities;
use Pollora\Adi\Infrastructure\WordPress\LedgerSchema;
use Pollora\Adi\Infrastructure\WordPress\RestBudgets;
use Pollora\Adi\Infrastructure\WordPress\WpdbBudgetLedger;
use Pollora\Adi\Infrastructure\WordPress\WpdbBudgetSettingsStore;

beforeEach(function (): void {
    global $wpdb, $wp_rest_server;

    (new LedgerSchema($wpdb))->install();
    (new Capabilities)->install();
    delete_option(WpdbBudgetSettingsStore::OPTION);
    $this->previous = get_current_user_id();
    $suffix = bin2hex(random_bytes(6));
    $this->agent = 'it-'.$suffix;
    $this->broken = 'broken-'.$suffix;

    $agents = new AgentRegistry;
    $agents->add((new AgentBuilder($this->agent))->instructions('Write.')->uses('it/write')->budget(perRun: 1, perMonth: 10));
    $agents->add((new AgentBuilder($this->broken))->instructions('')->uses('it/write'));
    $this->store = new WpdbBudgetSettingsStore($wpdb);
    $this->budgets = new EffectiveBudgets($this->store, new ConfiguredPricingSource([]));
    $this->ledger = fn (): WpdbBudgetLedger => new WpdbBudgetLedger($wpdb, $this->budgets->siteCap());

    $wp_rest_server = null;
    (new RestBudgets(
        $agents,
        fn (): EffectiveBudgets => $this->budgets,
        $this->ledger,
        fn (): ChangeBudgets => new ChangeBudgets($this->budgets, $this->store),
        static fn (): array => ['p/model'],
    ))->register();
    rest_get_server();

    $this->as = function (string ...$capabilities) use ($suffix): void {
        $user = wp_insert_user(['user_login' => 'budget-'.$suffix.'-'.bin2hex(random_bytes(4)), 'user_pass' => wp_generate_password(), 'role' => 'subscriber']);

        foreach ($capabilities as $capability) {
            get_userdata($user)->add_cap($capability);
        }

        wp_set_current_user($user);
    };
    $this->call = static function (string $method, array $body = []): WP_REST_Response {
        $request = new WP_REST_Request($method, '/adi/v1/budgets');
        $request->set_header('content-type', 'application/json');
        $request->set_body((string) wp_json_encode($body));

        return rest_do_request($request);
    };
});

afterEach(function (): void {
    global $wp_rest_server;

    delete_option(WpdbBudgetSettingsStore::OPTION);
    remove_all_actions('rest_api_init');
    add_action('rest_api_init', 'register_initial_settings', 10);
    add_action('rest_api_init', 'create_initial_rest_routes', 99);
    $wp_rest_server = null;
    wp_set_current_user($this->previous);
});

it('takes the right to manage budgets, to read as to change', function (string $method): void {
    ($this->as)(Capability::View->value, Capability::Approve->value, Capability::ManageAgents->value);

    expect(($this->call)($method, $method === 'POST' ? ['alert_percent' => 50] : [])->get_status())->toBe(403);
})->with(['GET', 'POST']);

it('shows the month, each agent and each model, priced or not', function (): void {
    ($this->as)(Capability::ManageBudgets->value);

    $data = ($this->call)('GET')->get_data();

    expect($data['unreadable'])->toBeFalse()
        ->and($data['alert_percent'])->toBe(80)
        ->and($data['site']['source'])->toBe('none')
        ->and($data['site']['cap_micros'])->toBeNull()
        ->and($data['agents'][0])->toMatchArray(['id' => $this->agent, 'valid' => true])
        ->and($data['agents'][0]['month']['cap_micros'])->toBe(10_000_000)
        ->and($data['agents'][1])->toMatchArray(['id' => $this->broken, 'valid' => false])
        ->and($data['models'])->toBe([['model' => 'p/model', 'routed' => true, 'source' => 'none', 'price' => null]]);
});

it('saves a cap the ledger enforces and a price the runs are charged with', function (): void {
    ($this->as)(Capability::ManageBudgets->value);

    $data = ($this->call)('POST', [
        'site_monthly_micros' => 0,
        'alert_percent' => 50,
        'prices' => [['model' => 'p/model', 'input_micros' => 3_000_000, 'output_micros' => 15_000_000]],
    ])->get_data();
    $run = Run::queue(wp_generate_uuid4(), $this->agent, Trigger::manual(), IdempotencyKey::for($this->agent, Trigger::manual()), new DateTimeImmutable, [], 1);

    expect($data['site'])->toMatchArray(['cap_micros' => 0, 'source' => 'admin'])
        ->and($data['models'][0]['source'])->toBe('admin')
        ->and($this->budgets->priceOf(new ModelRef('p', 'model'))?->output->micros)->toBe(15_000_000)
        ->and(fn () => ($this->ledger)()->reserve($run, new AgentBudget, Money::micros(1)))->toThrow(BudgetExceededException::class);

    $data = ($this->call)('POST', ['site_monthly_micros' => null, 'prices' => [['model' => 'p/model', 'remove' => true]]])->get_data();

    expect($data['site'])->toMatchArray(['cap_micros' => null, 'source' => 'none'])
        ->and($data['models'][0]['price'])->toBeNull()
        ->and($data['alert_percent'])->toBe(50);
});

it('refuses half a price, and an amount below zero', function (array $body): void {
    ($this->as)(Capability::ManageBudgets->value);

    expect(($this->call)('POST', $body)->get_status())->toBe(400)
        ->and($this->store->read()->isEmpty())->toBeTrue();
})->with([
    'no output' => [['prices' => [['model' => 'p/model', 'input_micros' => 1]]]],
    'negative' => [['site_monthly_micros' => -1]],
]);

it('spends nothing when the saved settings cannot be read, until they are replaced', function (): void {
    ($this->as)(Capability::ManageBudgets->value);
    update_option(WpdbBudgetSettingsStore::OPTION, '{broken', false);

    $data = ($this->call)('GET')->get_data();

    expect($data['unreadable'])->toBeTrue()
        ->and($data['site']['cap_micros'])->toBe(0);

    // A change that says nothing of the cap must not remove it.
    foreach ([['alert_percent' => 50], ['prices' => [['model' => 'p/model', 'input_micros' => 1, 'output_micros' => 1]]]] as $body) {
        expect(($this->call)('POST', $body)->get_status())->toBe(400)
            ->and(($this->call)('GET')->get_data()['site']['cap_micros'])->toBe(0);
    }

    $data = ($this->call)('POST', ['site_monthly_micros' => null])->get_data();

    expect($data['unreadable'])->toBeFalse()
        ->and($data['site']['cap_micros'])->toBeNull();
});
