<?php

declare(strict_types=1);

use Pollora\Adi\AgentBuilder;
use Pollora\Adi\AgentRegistry;
use Pollora\Adi\Application\DecideApproval;
use Pollora\Adi\Application\ExecuteRun;
use Pollora\Adi\Application\SettleRun;
use Pollora\Adi\Domain\Model\ModelRef;
use Pollora\Adi\Domain\Model\ModelRequest;
use Pollora\Adi\Domain\Model\ModelResponse;
use Pollora\Adi\Domain\Model\TokenUsage;
use Pollora\Adi\Domain\Port\Dispatcher;
use Pollora\Adi\Domain\Port\ModelGateway;
use Pollora\Adi\Domain\Port\ToolGateway;
use Pollora\Adi\Domain\Run\Run;
use Pollora\Adi\Domain\Tool\ToolCall;
use Pollora\Adi\Domain\Tool\ToolDefinition;
use Pollora\Adi\Domain\Tool\ToolEffect;
use Pollora\Adi\Domain\Tool\ToolResult;
use Pollora\Adi\Infrastructure\Pricing\ConfiguredPricingSource;
use Pollora\Adi\Infrastructure\Routing\ConfiguredModelRouter;
use Pollora\Adi\Infrastructure\WordPress\AgentAccount;
use Pollora\Adi\Infrastructure\WordPress\WpdbApprovalStore;
use Pollora\Adi\Infrastructure\WordPress\WpdbBudgetLedger;
use Pollora\Adi\Infrastructure\WordPress\WpdbConversationStore;
use Pollora\Adi\Infrastructure\WordPress\WpdbKillSwitch;
use Pollora\Adi\Infrastructure\WordPress\WpdbRunJournal;
use Pollora\Adi\Infrastructure\WordPress\WpdbRunStore;

/*
 * The real stores around a model and an ability that stand still: the model asks to
 * delete, then says it is done; the ability writes a line to a file each time it runs.
 */

function approvalExecution(string $agent, string $log): ExecuteRun
{
    global $wpdb;

    $agents = new AgentRegistry;
    $agents->add((new AgentBuilder($agent))->instructions('Delete.')->uses('site/delete'));

    $model = new class implements ModelGateway
    {
        public function send(ModelRequest $request): ModelResponse
        {
            $asked = count($request->messages) > 1;

            return new ModelResponse(
                new ModelRef('fake', 'fake-1'),
                $asked ? 'Done.' : '',
                new TokenUsage(10, 10),
                $asked ? [] : [
                    new ToolCall('call-1', 'site/delete', ['id' => 7, 'title' => 'Crème / "brûlée"', 'ratio' => 1.0, 'tags' => []]),
                    // Nobody is asked about it: read back from the database, it must still not run.
                    new ToolCall('call-2', 'site/delete', [], false),
                ],
            );
        }
    };
    $tools = new class($log) implements ToolGateway
    {
        public function __construct(private readonly string $log) {}

        public function describe(array $abilities): array
        {
            return [new ToolDefinition('site/delete', 'Delete.', effect: ToolEffect::Destructive)];
        }

        public function execute(ToolCall $call, Run $run): ToolResult
        {
            file_put_contents($this->log, "ran\n", FILE_APPEND | LOCK_EX);

            return ToolResult::success($call, 'deleted');
        }
    };

    return new ExecuteRun(
        $agents,
        new WpdbRunStore($wpdb),
        new WpdbRunJournal($wpdb),
        new WpdbConversationStore($wpdb),
        new ConfiguredModelRouter(['standard' => ['fake/fake-1']]),
        $model,
        $tools,
        new WpdbBudgetLedger($wpdb),
        new ConfiguredPricingSource(['fake/fake-1' => ['input' => 1, 'output' => 1]]),
        new WpdbKillSwitch($wpdb),
        new WpdbApprovalStore($wpdb),
    );
}

function approvalSettlement(): SettleRun
{
    global $wpdb;

    $dispatcher = new class implements Dispatcher
    {
        public function dispatch(string $runId): void {}
    };

    return new SettleRun(new WpdbRunStore($wpdb), new WpdbRunJournal($wpdb), new WpdbApprovalStore($wpdb), $dispatcher);
}

function approvalDecisions(): DecideApproval
{
    global $wpdb;

    return new DecideApproval(new WpdbRunStore($wpdb), new WpdbRunJournal($wpdb), new WpdbApprovalStore($wpdb), new AgentAccount, approvalSettlement());
}
