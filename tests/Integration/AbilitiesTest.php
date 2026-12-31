<?php

declare(strict_types=1);

use Pollora\Adi\AgentBuilder;
use Pollora\Adi\Application\CancelRun;
use Pollora\Adi\Application\StartRun;
use Pollora\Adi\Domain\Access\Capability;
use Pollora\Adi\Domain\Agent\AgentBudget;
use Pollora\Adi\Domain\Agent\Trigger;
use Pollora\Adi\Domain\Exception\BudgetExceededException;
use Pollora\Adi\Domain\Exception\InvalidAgentDefinitionException;
use Pollora\Adi\Domain\Model\Message;
use Pollora\Adi\Domain\Money;
use Pollora\Adi\Domain\Port\Dispatcher;
use Pollora\Adi\Domain\Run\Run;
use Pollora\Adi\Domain\Run\RunStatus;
use Pollora\Adi\Infrastructure\WordPress\AdiAbilities;
use Pollora\Adi\Infrastructure\WordPress\AgentAccount;
use Pollora\Adi\Infrastructure\WordPress\Capabilities;
use Pollora\Adi\Infrastructure\WordPress\LedgerSchema;
use Pollora\Adi\Infrastructure\WordPress\MissionSchema;
use Pollora\Adi\Infrastructure\WordPress\RunSchema;
use Pollora\Adi\Infrastructure\WordPress\WpAbilityCatalog;
use Pollora\Adi\Infrastructure\WordPress\WpdbBudgetLedger;
use Pollora\Adi\Infrastructure\WordPress\WpdbChangesetStore;
use Pollora\Adi\Infrastructure\WordPress\WpdbConversationStore;
use Pollora\Adi\Infrastructure\WordPress\WpdbKillSwitch;
use Pollora\Adi\Infrastructure\WordPress\WpdbRunJournal;

require_once __DIR__.'/mission.php';

const ADI_ABILITIES = ['adi/list-agents', 'adi/run-agent', 'adi/start-mission', 'adi/get-run', 'adi/cancel-run'];

/** A user holding these rights and nothing else. */
function person(Capability ...$capabilities): int
{
    $user = wp_insert_user(['user_login' => 'mcp-'.bin2hex(random_bytes(8)), 'user_pass' => wp_generate_password(), 'role' => 'subscriber']);

    foreach ($capabilities as $capability) {
        get_userdata($user)->add_cap($capability->value);
    }

    return $user;
}

function ask(string $ability, array $input = []): mixed
{
    return wp_get_ability($ability)->execute($input);
}

beforeEach(function (): void {
    global $wpdb;

    (new RunSchema($wpdb))->install();
    (new MissionSchema($wpdb))->install();
    (new LedgerSchema($wpdb))->install();
    (new Capabilities)->install();

    foreach (['adi_missions', 'adi_workflows', 'adi_runs', 'adi_run_messages', 'adi_budgets', 'adi_ledger'] as $table) {
        $wpdb->query($wpdb->prepare('TRUNCATE TABLE %i', $wpdb->prefix.$table));
    }

    $this->previous = get_current_user_id();
    $this->site = $site = new MissionSite($wpdb);
    $site->declare();
    $dispatcher = new class implements Dispatcher
    {
        public function dispatch(string $runId): void {}
    };
    $this->register = function (bool $redacted = false) use ($wpdb, $site, $dispatcher): void {
        $abilities = new AdiAbilities(
            $site->agents,
            $site->missions,
            $site->runs,
            $site->store,
            new WpdbConversationStore($wpdb),
            new WpdbChangesetStore($wpdb),
            static fn (): StartRun => new StartRun($site->agents, $site->runs, $dispatcher, new WpdbKillSwitch($wpdb)),
            static fn () => $site->start,
            static fn (): CancelRun => new CancelRun($site->runs, new WpdbRunJournal($wpdb), new AgentAccount),
            static fn () => $site->decide,
            $redacted,
        );
        // The registries may already be built: fire the hooks by hand, with adi's alone on them.
        $hooks = ['wp_abilities_api_categories_init', 'wp_abilities_api_init'];
        $others = array_intersect_key($GLOBALS['wp_filter'], array_flip($hooks));
        array_map(remove_all_actions(...), $hooks);
        $GLOBALS['wp_filter'] = array_diff_key($GLOBALS['wp_filter'], array_flip($hooks));
        $abilities->register();
        do_action('wp_abilities_api_categories_init', WP_Ability_Categories_Registry::get_instance());
        do_action('wp_abilities_api_init', WP_Abilities_Registry::get_instance());
        array_map(remove_all_actions(...), $hooks);
        $GLOBALS['wp_filter'] = $others + $GLOBALS['wp_filter'];
    };

    wp_get_abilities();
    foreach (ADI_ABILITIES as $name) {
        if (wp_has_ability($name)) {
            wp_unregister_ability($name);
        }
    }

    ($this->register)();
    $this->asker = person(Capability::RunTasks);
    wp_set_current_user($this->asker);
});

afterEach(function (): void {
    foreach (ADI_ABILITIES as $name) {
        if (wp_has_ability($name)) {
            wp_unregister_ability($name);
        }
    }

    wp_set_current_user($this->previous);
});

it('publishes five abilities for outside assistants, none of which decides anything', function (): void {
    $published = array_values(array_filter(array_keys(wp_get_abilities()), static fn (string $name): bool => str_starts_with($name, 'adi/')));

    expect($published)->toEqualCanonicalizing(ADI_ABILITIES);

    foreach ($published as $name) {
        $meta = wp_get_ability($name)->get_meta();

        expect($meta['mcp']['public'])->toBeTrue()
            ->and($meta['oauth_scope'])->toBe('adi:run')
            ->and($meta['annotations']['readonly'])->toBe(in_array($name, ['adi/list-agents', 'adi/get-run'], true))
            ->and(WpAbilityCatalog::isOffered(wp_get_ability($name)))->toBeFalse();
    }
});

it('starts a run for the person connected, marked as delegated, and gives back what it answered', function (): void {
    global $wpdb;

    $started = ask('adi/run-agent', ['agent' => 'one', 'inputs' => ['page' => 3], 'key' => 'once']);
    $run = $this->site->runs->find($started['id']);

    expect($run->initiatedBy)->toBe($this->asker)
        ->and($run->delegated)->toBeTrue()
        ->and($run->inputs)->toBe(['page' => 3])
        ->and(ask('adi/run-agent', ['agent' => 'one', 'inputs' => ['page' => 3], 'key' => 'once'])->get_error_code())->toBe('adi_duplicate_task');

    (new WpdbConversationStore($wpdb))->append($run->id, 0, Message::model('All done.'));
    $running = $this->site->runs->update($run->become(RunStatus::Running, new DateTimeImmutable));
    $this->site->runs->update($running->become(RunStatus::Completed, new DateTimeImmutable));
    $read = ask('adi/get-run', ['id' => $run->id]);

    expect($read['status'])->toBe('completed')
        ->and($read['result'])->toBe('All done.')
        ->and($read['changes'])->toBe([]);
});

it('sends nothing of what a run handled where the site redacts', function (): void {
    foreach (ADI_ABILITIES as $name) {
        wp_unregister_ability($name);
    }

    ($this->register)(true);
    $id = ask('adi/run-agent', ['agent' => 'one'])['id'];

    expect(ask('adi/get-run', ['id' => $id]))->not->toHaveKeys(['result', 'changes', 'reason']);
});

it('says a run is another\'s to nobody, and facts alone to who only follows', function (): void {
    $id = ask('adi/run-agent', ['agent' => 'one'])['id'];

    wp_set_current_user(person(Capability::RunTasks));

    expect(ask('adi/get-run', ['id' => $id])->get_error_code())->toBe('adi_not_found')
        ->and(ask('adi/cancel-run', ['id' => $id])->get_error_code())->toBe('adi_not_cancellable');

    wp_set_current_user(person(Capability::View));
    $read = ask('adi/get-run', ['id' => $id]);

    expect($read['agent'])->toBe('one')
        ->and($read)->not->toHaveKeys(['result', 'changes', 'reason']);
});

it('lets whoever asked stop their run or their mission, without the right to approve', function (): void {
    $run = ask('adi/run-agent', ['agent' => 'one'])['id'];
    $mission = ask('adi/start-mission', ['mission' => 'digest'])['id'];
    $this->site->workflow->drive($mission);

    expect(ask('adi/cancel-run', ['id' => $run])['status'])->toBe('cancelled')
        ->and(ask('adi/get-run', ['id' => $mission])['steps'])->toHaveCount(4)
        ->and(ask('adi/cancel-run', ['id' => $mission])['status'])->toBe('cancelled')
        ->and(ask('adi/cancel-run', ['id' => $mission])->get_error_code())->toBe('adi_not_cancellable')
        ->and($this->site->runs->find((string) $this->site->mission($mission)->steps['left']->runId)->status)->toBe(RunStatus::Cancelled);
});

it('refuses who holds no right, and an agent even with one', function (): void {
    wp_set_current_user(person());

    expect(ask('adi/list-agents')->get_error_code())->toBe('ability_invalid_permissions');

    $agent = (new AgentAccount)->id('one');
    get_userdata($agent)->add_cap(Capability::RunTasks->value);
    wp_set_current_user($agent);

    expect(ask('adi/run-agent', ['agent' => 'one'])->get_error_code())->toBe('ability_invalid_permissions');
});

it('lists what can be given work', function (): void {
    $listed = ask('adi/list-agents');

    expect(array_column($listed['agents'], 'id'))->toBe(['one', 'two', 'three'])
        ->and($listed['missions'])->toBe([['id' => 'digest', 'label' => 'digest']]);
});

it('gives no agent the abilities that start agents', function (): void {
    (new AgentBuilder('multiplier'))->instructions('Multiply.')->uses('adi/run-agent')->build();
})->throws(InvalidAgentDefinitionException::class);

it('holds the whole of a delegated mission to the envelope set aside for it', function (): void {
    global $wpdb;

    $mission = ask('adi/start-mission', ['mission' => 'digest'])['id'];
    $this->site->workflow->drive($mission);
    $run = $this->site->runs->find((string) $this->site->mission($mission)->steps['left']->runId);
    $own = $this->site->runs->find(ask('adi/run-agent', ['agent' => 'one'])['id']);
    $ledger = new WpdbBudgetLedger($wpdb, delegatedMonthly: Money::micros(100));

    expect($run->delegated)->toBeTrue()
        ->and(fn () => $ledger->reserve($run, new AgentBudget, Money::micros(101)))->toThrow(BudgetExceededException::class);

    $ledger->debit($ledger->reserve($own, new AgentBudget, Money::micros(60)), Money::micros(60));

    expect($ledger->delegated()->spent->micros)->toBe(60)
        ->and(fn () => $ledger->reserve($run, new AgentBudget, Money::micros(41)))->toThrow(BudgetExceededException::class);

    // Work asked in the admin is not held by it.
    $local = (new StartRun($this->site->agents, $this->site->runs, new class implements Dispatcher
    {
        public function dispatch(string $runId): void {}
    }, new WpdbKillSwitch($wpdb)))->start('two', Trigger::manual(), [], $this->asker);

    expect($local)->toBeInstanceOf(Run::class)
        ->and($local->delegated)->toBeFalse()
        ->and($ledger->reserve($local, new AgentBudget, Money::micros(5_000))->amount->micros)->toBe(5_000);
});
