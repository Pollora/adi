<?php

declare(strict_types=1);

namespace Pollora\Adi\Infrastructure\WordPress;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Pollora\Adi\AgentRegistry;
use Pollora\Adi\Application\EffectiveBudgets;
use Pollora\Adi\Domain\Access\Capability;
use Pollora\Adi\Domain\Agent\AdminField;
use Pollora\Adi\Domain\Agent\AgentDefinition;
use Pollora\Adi\Domain\Agent\Trigger;
use Pollora\Adi\Domain\Agent\TriggerType;
use Pollora\Adi\Domain\Approval\Approval;
use Pollora\Adi\Domain\Approval\FourEyes;
use Pollora\Adi\Domain\Budget\Spending;
use Pollora\Adi\Domain\Change\Change;
use Pollora\Adi\Domain\Change\RecordedChange;
use Pollora\Adi\Domain\Money;
use Pollora\Adi\Domain\Port\ApprovalCounter;
use Pollora\Adi\Domain\Port\ApprovalStore;
use Pollora\Adi\Domain\Port\BudgetReader;
use Pollora\Adi\Domain\Port\ChangePreview;
use Pollora\Adi\Domain\Port\ChangesetStore;
use Pollora\Adi\Domain\Port\ConversationStore;
use Pollora\Adi\Domain\Port\KillSwitch;
use Pollora\Adi\Domain\Port\RunJournal;
use Pollora\Adi\Domain\Port\RunSearch;
use Pollora\Adi\Domain\Port\RunStore;
use Pollora\Adi\Domain\Port\StopState;
use Pollora\Adi\Domain\Run\Run;
use Pollora\Adi\Domain\Run\RunEvent;
use Pollora\Adi\Domain\Run\RunFilter;
use Pollora\Adi\Domain\Run\RunStatus;
use Pollora\Adi\Domain\Tool\ToolCall;
use Throwable;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * The `adi/v1` routes, for AdiTrainer and integrations.
 *
 * Every route asks for a right of the signed in person; an agent user is refused
 * whatever its role. Reading a run takes `adi_view`. What it holds, such as the
 * inputs, the arguments of its calls and the values it changed, takes `adi_approve`.
 */
final readonly class RestApi
{
    private const int PAGE_LIMIT = 100;

    private RestRoute $route;

    public function __construct(
        private AgentRegistry $agents,
        private RunStore&RunSearch $runs,
        private RunJournal $journal,
        private ApprovalStore&ApprovalCounter $approvals,
        private ChangesetStore $changesets,
        private AgentAccount $account = new AgentAccount,
        private bool $redacted = false,
        private ?BudgetReader $budgets = null,
        private (KillSwitch&StopState)|null $killSwitch = null,
        private bool $fourEyes = false,
        private ?ConversationStore $conversations = null,
        private ?ChangePreview $preview = null,
        private ?Closure $alertPercent = null,
    ) {
        $this->route = new RestRoute($account);
    }

    /**
     * Call once when your code boots.
     *
     * Give `$redacted` what the retention says: what a run was given is then never sent,
     * even before the purge erased it. With `$budgets` and `$killSwitch`, agents say
     * what they spent and whether they are stopped, and `/status` answers. Give
     * `$fourEyes` the answer given to the use cases. With `$conversations` and
     * `$preview`, a waiting request says why it was made and what it would change.
     */
    public function register(): void
    {
        $this->route->onInit($this->routes(...));
    }

    private function routes(): void
    {
        if ($this->budgets instanceof BudgetReader && $this->killSwitch !== null) {
            $this->read('/status', Capability::View, $this->status(...), ['since' => ['type' => 'string', 'format' => 'date-time', 'required' => true]]);
        }

        $this->read('/agents', Capability::View, $this->agents(...));
        $this->read('/tasks/agents', Capability::RunTasks, $this->assignable(...));
        $this->read('/agents/(?P<id>'.RestRoute::AGENT.')', Capability::View, $this->agent(...));
        $this->read('/runs', Capability::View, $this->runs(...), $this->paging() + [
            'agent' => ['type' => 'string', 'maxLength' => 191],
            'status' => ['type' => 'string', 'enum' => array_map(static fn (RunStatus $case): string => $case->value, RunStatus::cases())],
            'from' => ['type' => 'string', 'format' => 'date-time'],
            'to' => ['type' => 'string', 'format' => 'date-time'],
            // What a run changed is content: searching by it takes adi_approve.
            'object_type' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 64],
            'object_id' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 191],
            'awaiting_apply' => ['type' => 'boolean', 'default' => false],
        ]);
        $this->read('/runs/'.RestRoute::UUID, Capability::View, $this->run(...));
        $this->read('/runs/'.RestRoute::UUID.'/changes', Capability::Approve, $this->changes(...));
        $this->read('/approvals', Capability::Approve, $this->approvals(...), ['per_page' => $this->paging()['per_page']]);
    }

    /**
     * @param  non-falsy-string  $route
     * @param  Closure(WP_REST_Request<array<string, mixed>>): (WP_REST_Response|WP_Error)  $answer
     * @param  array<string, array<string, mixed>>  $arguments
     */
    private function read(string $route, Capability $capability, Closure $answer, array $arguments = []): void
    {
        $this->route->add(WP_REST_Server::READABLE, $route, $capability, $answer, $arguments);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function paging(): array
    {
        return [
            'page' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100_000, 'default' => 1],
            'per_page' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::PAGE_LIMIT, 'default' => 20],
        ];
    }

    /**
     * The site at a glance: counts and amounts only, nothing a run holds.
     *
     * @param  WP_REST_Request<array<string, mixed>>  $request
     */
    private function status(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        if (! $this->budgets instanceof BudgetReader || $this->killSwitch === null) {
            return RestRoute::notFound('The status is not available.');
        }

        $since = new DateTimeImmutable((string) $request['since'], new DateTimeZone('UTC'));
        $runs = [];

        foreach (RunStatus::cases() as $status) {
            $runs[$status->value] = $this->runs->total(new RunFilter(status: $status, from: $since));
        }

        return new WP_REST_Response([
            'stopped' => $this->killSwitch->stopsAll(),
            'runs' => $runs,
            'pending_approvals' => $this->approvals->pendingCount(),
            'alert_percent' => $this->alertPercent instanceof Closure ? ($this->alertPercent)() : EffectiveBudgets::ALERT_PERCENT,
            'month' => $this->describeSpending($this->budgets->site(), $this->budgets->siteCap()),
        ]);
    }

    /**
     * @return array<string, int|null>
     */
    private function describeSpending(Spending $spending, ?Money $cap): array
    {
        return ['spent_micros' => $spending->spent->micros, 'reserved_micros' => $spending->reserved->micros, 'cap_micros' => $cap?->micros];
    }

    /**
     * How an agent stands now.
     *
     * @return array<string, mixed>
     */
    private function standing(AgentDefinition $agent): array
    {
        $last = $this->runs->matching(new RunFilter($agent->id), 1, 0)[0] ?? null;
        $standing = [
            'origin' => $this->agents->isAuthored($agent->id) ? 'admin' : 'code',
            'last_run' => $last instanceof Run ? ['id' => $last->id, 'status' => $last->status->value, 'queued_at' => $last->queuedAt->format(DATE_ATOM)] : null,
        ];

        if ($this->budgets instanceof BudgetReader && $this->killSwitch !== null) {
            $standing['stopped'] = $this->killSwitch->stops($agent->id);
            $standing['month'] = $this->describeSpending($this->budgets->agent($agent->id), $agent->budget->perMonth);
        }

        return $standing;
    }

    private function agents(): WP_REST_Response
    {
        return new WP_REST_Response(array_map($this->describeAgent(...), $this->agents->ids()));
    }

    /**
     * @param  WP_REST_Request<array<string, mixed>>  $request
     */
    private function agent(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $id = (string) $request['id'];

        return $this->agents->has($id) ? new WP_REST_Response($this->describeAgent($id)) : RestRoute::notFound('There is no such agent.');
    }

    /**
     * An agent without its instructions. One that is declared wrong is named as such,
     * and does not hide the others.
     *
     * @return array<string, mixed>
     */
    private function describeAgent(string $id): array
    {
        try {
            $agent = $this->agents->get($id);
        } catch (Throwable $error) {
            error_log(sprintf('adi: agent "%s" cannot be read (%s)', $id, $error::class));

            return ['id' => $id, 'valid' => false, 'origin' => $this->agents->isAuthored($id) ? 'admin' : 'code'] + $this->repairable($id);
        }

        $declared = $this->agents->declared($id);

        return [
            'id' => $agent->id,
            'valid' => true,
            'label' => $agent->label,
            'abilities' => $agent->abilities,
            'dry_run' => $agent->policy->dryRun,
            'triggers' => array_map(static fn (Trigger $trigger): array => ['type' => $trigger->type->value, 'name' => $trigger->name], $agent->triggers),
            'editable' => array_map(static fn (AdminField $field): string => $field->value, $declared->adminEditable),
            'settings' => $this->settingsOf($agent),
            'declared' => $this->settingsOf($declared),
        ] + $this->standing($agent);
    }

    /**
     * @param  WP_REST_Request<array<string, mixed>>  $request
     */
    private function runs(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $text = static fn (string $name): ?string => $request[$name] === null ? null : (string) $request[$name];
        $moment = static fn (string $name): ?DateTimeImmutable => $text($name) === null ? null : new DateTimeImmutable($text($name), new DateTimeZone('UTC'));
        $approver = $this->account->may(get_current_user_id(), Capability::Approve);
        $type = $text('object_type');

        if ($type === null && $text('object_id') !== null) {
            return new WP_Error('adi_object_type_missing', 'Name the type of the object with its id.', ['status' => 400]);
        }

        if ($type !== null && ! $approver) {
            return new WP_Error('adi_forbidden', 'You are not allowed to search runs by what they changed.', ['status' => 403]);
        }

        $awaitingApply = (bool) $request['awaiting_apply'];

        if ($awaitingApply && ! $approver) {
            return new WP_Error('adi_forbidden', 'You are not allowed to see what waits to be applied.', ['status' => 403]);
        }

        $status = $text('status') === null ? null : RunStatus::from((string) $text('status'));
        $filter = new RunFilter($text('agent'), $status, $moment('from'), $moment('to'), $type, $text('object_id'), $awaitingApply);
        $perPage = (int) $request['per_page'];
        $total = $this->runs->total($filter);
        $response = new WP_REST_Response(array_map(
            // A reason is content, like the inputs: it may quote what the run was given.
            fn (Run $run): array => $this->describeRun($run)
                + ($approver ? ['reason' => $run->reason] : [])
                + ($awaitingApply ? ['may_approve' => ! FourEyes::forbids($this->fourEyes, $run, get_current_user_id())] : []),
            $this->runs->matching($filter, $perPage, ((int) $request['page'] - 1) * $perPage),
        ));
        $response->header('X-WP-Total', (string) $total);
        $response->header('X-WP-TotalPages', (string) (int) ceil($total / $perPage));

        return $response;
    }

    /**
     * @param  WP_REST_Request<array<string, mixed>>  $request
     */
    private function run(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $run = $this->runs->find((string) $request['id']);

        if (! $run instanceof Run) {
            return RestRoute::notFound('There is no such run.');
        }

        $approver = $this->account->may(get_current_user_id(), Capability::Approve);
        $events = array_map(static function (RunEvent $event) use ($approver): array {
            $shown = $approver ? $event : $event->withoutContent();

            return ['type' => $shown->type->value, 'at' => $shown->at->format(DATE_ATOM), 'details' => (object) $shown->details];
        }, $this->journal->of($run->id));

        return new WP_REST_Response($this->describeRun($run)
            + ($approver ? ['reason' => $run->reason] + ($this->redacted ? [] : ['inputs' => (object) $run->inputs]) : [])
            + ['events' => $events]);
    }

    /**
     * @return array<string, mixed>
     */
    private function describeRun(Run $run): array
    {
        return [
            'id' => $run->id,
            'agent' => $run->agentId,
            'status' => $run->status->value,
            'dry_run' => $run->dryRun,
            'delegated' => $run->delegated,
            'trigger' => ['type' => $run->trigger->type->value, 'name' => $run->trigger->name],
            'initiated_by' => $run->initiatedBy,
            'cost_micros' => $run->cost->micros,
            'steps' => $run->steps,
            'queued_at' => $run->queuedAt->format(DATE_ATOM),
            'changed_at' => $run->changedAt->format(DATE_ATOM),
        ];
    }

    /**
     * @param  WP_REST_Request<array<string, mixed>>  $request
     */
    private function changes(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $run = $this->runs->find((string) $request['id']);

        if (! $run instanceof Run) {
            return RestRoute::notFound('There is no such run.');
        }

        return new WP_REST_Response(array_map(static fn (RecordedChange $change): array => [
            'id' => $change->id,
            'ability' => $change->ability,
            'status' => $change->status->value,
            'reversible' => $change->reversible(),
            'type' => $change->change?->type,
            'object_id' => $change->change?->objectId,
            'before' => $change->change?->before,
            'after' => $change->change?->after,
            'created_at' => $change->createdAt->format(DATE_ATOM),
        ], $this->changesets->of($run->id)));
    }

    /**
     * @param  WP_REST_Request<array<string, mixed>>  $request
     */
    private function approvals(WP_REST_Request $request): WP_REST_Response
    {
        return new WP_REST_Response(array_map($this->describeApproval(...), $this->approvals->pending((int) $request['per_page'])));
    }

    /**
     * What somebody is asked to decide.
     *
     * @return array<string, mixed>
     */
    private function describeApproval(Approval $approval): array
    {
        $run = $this->runs->find($approval->runId);
        $user = $run?->initiatedBy === null ? false : get_userdata($run->initiatedBy);

        return [
            'id' => $approval->id,
            'run' => $approval->runId,
            'agent' => $run?->agentId,
            'ability' => $approval->ability,
            'arguments' => (object) $approval->arguments,
            'requested_at' => $approval->requestedAt->format(DATE_ATOM),
            'initiated_by' => $run?->initiatedBy,
            'initiator' => $user === false ? null : $user->display_name,
            // Refusing stays open to whoever may decide.
            'may_approve' => $run instanceof Run && ! FourEyes::forbids($this->fourEyes, $run, get_current_user_id()),
            'justification' => $this->justification($approval),
            'changes' => $run instanceof Run ? $this->foreseen($approval, $run) : null,
        ];
    }

    /**
     * What the model wrote along with the call. A site that redacts does not show it.
     */
    private function justification(Approval $approval): ?string
    {
        if ($this->redacted || ! $this->conversations instanceof ConversationStore) {
            return null;
        }

        $text = ($this->conversations->of($approval->runId)[$approval->position] ?? null)?->text;

        return $text === '' ? null : $text;
    }

    /**
     * @return list<array<string, mixed>>|null
     */
    private function foreseen(Approval $approval, Run $run): ?array
    {
        $call = new ToolCall($approval->id, $approval->ability, $approval->arguments, position: $approval->position, index: $approval->index);
        $changes = $this->preview?->preview($call, $run);

        return $changes === null ? null : array_map(static fn (Change $change): array => [
            'type' => $change->type,
            'object_id' => $change->objectId,
            'before' => $change->before,
            'after' => $change->after,
        ], $changes);
    }

    /**
     * The agents a task can be given to, for who gives tasks without reading the rest.
     */
    private function assignable(): WP_REST_Response
    {
        $agents = [];

        foreach ($this->agents->ids() as $id) {
            try {
                $agent = $this->agents->get($id);
            } catch (Throwable) {
                continue;
            }

            $agents[] = ['id' => $agent->id, 'label' => $agent->label, 'dry_run' => $agent->policy->dryRun];
        }

        return new WP_REST_Response($agents);
    }

    /**
     * The values an admin may change, as they stand in a definition.
     *
     * @return array<string, mixed>
     */
    private function settingsOf(AgentDefinition $agent): array
    {
        $schedules = array_values(array_filter($agent->triggers, static fn (Trigger $trigger): bool => $trigger->type === TriggerType::Schedule));

        return [
            'enabled' => $agent->enabled,
            'schedule' => $schedules[0]->name ?? '',
            'run_micros' => $agent->budget->perRun?->micros,
            'month_micros' => $agent->budget->perMonth?->micros,
            'approval' => $agent->policy->approval->value,
        ];
    }

    /**
     * An agent the code declares right, broken by the settings saved for it: what an
     * admin needs to give it back to the code.
     *
     * @return array<string, mixed>
     */
    private function repairable(string $id): array
    {
        try {
            $declared = $this->agents->declared($id);
        } catch (Throwable) {
            return [];
        }

        return [
            'label' => $declared->label,
            'settings_unreadable' => true,
            'editable' => array_map(static fn (AdminField $field): string => $field->value, $declared->adminEditable),
            'declared' => $this->settingsOf($declared),
        ];
    }
}
