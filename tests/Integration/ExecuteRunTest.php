<?php

declare(strict_types=1);

use Pollora\Adi\AgentBuilder;
use Pollora\Adi\AgentRegistry;
use Pollora\Adi\Application\ExecuteRun;
use Pollora\Adi\Application\StartRun;
use Pollora\Adi\Domain\Agent\Trigger;
use Pollora\Adi\Domain\Port\Dispatcher;
use Pollora\Adi\Domain\Run\RunEventType;
use Pollora\Adi\Domain\Run\RunStatus;
use Pollora\Adi\Infrastructure\Pricing\ConfiguredPricingSource;
use Pollora\Adi\Infrastructure\Routing\ConfiguredModelRouter;
use Pollora\Adi\Infrastructure\WordPress\AbilityToolGateway;
use Pollora\Adi\Infrastructure\WordPress\AgentAccount;
use Pollora\Adi\Infrastructure\WordPress\AiClientModelGateway;
use Pollora\Adi\Infrastructure\WordPress\LedgerSchema;
use Pollora\Adi\Infrastructure\WordPress\RunSchema;
use Pollora\Adi\Infrastructure\WordPress\WpdbApprovalStore;
use Pollora\Adi\Infrastructure\WordPress\WpdbBudgetLedger;
use Pollora\Adi\Infrastructure\WordPress\WpdbConversationStore;
use Pollora\Adi\Infrastructure\WordPress\WpdbKillSwitch;
use Pollora\Adi\Infrastructure\WordPress\WpdbRunJournal;
use Pollora\Adi\Infrastructure\WordPress\WpdbRunStore;

require_once __DIR__.'/FakeProvider.php';

it('carries a queued run through a model, an ability of core and back', function (): void {
    global $wpdb;

    (new RunSchema($wpdb))->install();
    (new LedgerSchema($wpdb))->install();

    $call = ['id' => 'call-1', 'type' => 'function', 'function' => ['name' => 'wpab__core__get-site-info', 'arguments' => '{}']];
    $answers = [
        ['content' => null, 'tool_calls' => [$call]],
        ['content' => 'The site has a name.'],
    ];
    $sent = [];
    $intercept = function (mixed $preempt, array $arguments, string $url) use (&$answers, &$sent): mixed {
        if (! str_starts_with($url, FakeProvider::URL)) {
            return $preempt;
        }

        if (str_ends_with($url, '/models')) {
            $body = ['data' => [['id' => 'fake-1']]];
        } else {
            $sent[] = json_decode((string) $arguments['body'], true);
            $message = array_shift($answers);
            $body = [
                'id' => 'completion',
                'choices' => [['index' => 0, 'message' => ['role' => 'assistant'] + $message, 'finish_reason' => isset($message['tool_calls']) ? 'tool_calls' : 'stop']],
                'usage' => ['prompt_tokens' => 1000, 'completion_tokens' => 100, 'total_tokens' => 1100],
            ];
        }

        return ['headers' => [], 'body' => (string) wp_json_encode($body), 'response' => ['code' => 200, 'message' => ''], 'cookies' => [], 'filename' => null];
    };
    add_filter('pre_http_request', $intercept, 10, 3);
    FakeProvider::install();

    $name = 'it-'.bin2hex(random_bytes(6));
    $agents = new AgentRegistry;
    $agents->add((new AgentBuilder($name))->instructions('Describe the site.')->uses('core/get-site-info'));
    $account = new AgentAccount;
    get_userdata($account->id($name))->add_cap('manage_options');

    $runs = new WpdbRunStore($wpdb);
    $journal = new WpdbRunJournal($wpdb);
    $conversations = new WpdbConversationStore($wpdb);
    $dispatcher = new class implements Dispatcher
    {
        public function dispatch(string $runId): void {}
    };

    try {
        $queued = (new StartRun($agents, $runs, $dispatcher, new WpdbKillSwitch($wpdb)))->start($name, Trigger::manual());
        (new ExecuteRun(
            $agents,
            $runs,
            $journal,
            $conversations,
            new ConfiguredModelRouter(['standard' => [FakeProvider::ID.'/fake-1']]),
            new AiClientModelGateway,
            new AbilityToolGateway($agents, $account),
            new WpdbBudgetLedger($wpdb),
            new ConfiguredPricingSource([FakeProvider::ID.'/fake-1' => ['input' => 2, 'output' => 10]]),
            new WpdbKillSwitch($wpdb),
            new WpdbApprovalStore($wpdb),
        ))->execute($queued->id);
    } finally {
        remove_filter('pre_http_request', $intercept);
    }

    $run = $runs->find($queued->id);
    $envelope = $wpdb->get_row($wpdb->prepare('SELECT spent, reserved FROM %i WHERE envelope = %s', (new LedgerSchema($wpdb))->budgets(), 'run:'.$queued->id), ARRAY_A);

    expect($run?->reason)->toBeNull()
        ->and($run?->status)->toBe(RunStatus::Completed)
        ->and($run?->steps)->toBe(2)
        ->and($run?->cost->micros)->toBe(6000)
        ->and(array_map(intval(...), $envelope))->toBe(['spent' => 6000, 'reserved' => 0])
        ->and($sent[1]['messages'][3]['content'])->toContain((string) get_bloginfo('name'))
        ->and($conversations->of($queued->id))->toHaveCount(4)
        ->and(array_map(static fn ($event) => $event->type, $journal->of($queued->id)))->toBe([
            RunEventType::StatusChanged,
            RunEventType::ModelCalled,
            RunEventType::ToolStarted,
            RunEventType::ToolCalled,
            RunEventType::ModelCalled,
            RunEventType::StatusChanged,
        ]);
});
