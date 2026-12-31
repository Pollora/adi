<?php

declare(strict_types=1);

namespace Pollora\Adi\Infrastructure\WordPress;

use Closure;
use Pollora\Adi\AgentRegistry;
use Pollora\Adi\Application\ApplyChangeset;
use Pollora\Adi\Application\CancelRun;
use Pollora\Adi\Application\ChangeSettings;
use Pollora\Adi\Application\DecideApproval;
use Pollora\Adi\Application\EstimateTask;
use Pollora\Adi\Application\PreviewEdit;
use Pollora\Adi\Application\StartRun;
use Pollora\Adi\Application\UndoRun;
use Pollora\Adi\Domain\Access\Capability;
use Pollora\Adi\Domain\Agent\AdminField;
use Pollora\Adi\Domain\Agent\ApprovalRequirement;
use Pollora\Adi\Domain\Agent\Trigger;
use Pollora\Adi\Domain\Approval\Approval;
use Pollora\Adi\Domain\Change\Change;
use Pollora\Adi\Domain\Change\Unrestored;
use Pollora\Adi\Domain\Exception\AgentStoppedException;
use Pollora\Adi\Domain\Exception\ApprovalException;
use Pollora\Adi\Domain\Exception\ChangesetException;
use Pollora\Adi\Domain\Exception\InvalidAgentDefinitionException;
use Pollora\Adi\Domain\Exception\InvalidRunInputException;
use Pollora\Adi\Domain\Money;
use Pollora\Adi\Domain\Port\ApprovalStore;
use Pollora\Adi\Domain\Port\RunStore;
use Pollora\Adi\Domain\Run\Run;
use Pollora\Adi\Domain\Uuid;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * The routes of `adi/v1` that change something: give a task, decide, apply and undo.
 *
 * The person is always the signed in one. A decision, an apply or an undo is taken
 * by a person in their browser: an application password, which an assistant may
 * hold, is refused unless the site says otherwise.
 */
final readonly class RestActions
{
    private RestRoute $route;

    private AgentAccount $account;

    /**
     * @param  Closure(): StartRun  $start
     * @param  Closure(): DecideApproval  $decide
     * @param  Closure(): ApplyChangeset  $apply
     * @param  Closure(): UndoRun  $undo
     * @param  bool  $applicationPasswordsMayDecide  Let an integration approve, apply and undo.
     * @param  (Closure(): CancelRun)|null  $cancel  Without it, there is no route to cancel.
     * @param  (Closure(): EstimateTask)|null  $estimate  Without it, there is no route to price a task.
     * @param  (Closure(): ChangeSettings)|null  $settings  Without it, there is no route to change the settings of an agent.
     * @param  (Closure(): PreviewEdit)|null  $preview  Without it, there is no route to preview changed arguments.
     */
    public function __construct(
        private AgentRegistry $agents,
        private RunStore $runs,
        private ApprovalStore $approvals,
        private Closure $start,
        private Closure $decide,
        private Closure $apply,
        private Closure $undo,
        AgentAccount $account = new AgentAccount,
        private bool $applicationPasswordsMayDecide = false,
        private ?Closure $cancel = null,
        private ?Closure $estimate = null,
        private ?Closure $settings = null,
        private ?Closure $preview = null,
    ) {
        $this->account = $account;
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
        $this->route->add(WP_REST_Server::CREATABLE, '/tasks', Capability::RunTasks, $this->task(...), [
            'agent' => ['type' => 'string', 'required' => true, 'maxLength' => 191, 'pattern' => '^'.RestRoute::AGENT.'\z'],
            'inputs' => ['type' => 'object', 'default' => []],
            'dry_run' => ['type' => 'boolean', 'default' => false],
            'key' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 100],
        ]);

        if ($this->estimate instanceof Closure) {
            $this->route->add(WP_REST_Server::CREATABLE, '/tasks/estimate', Capability::RunTasks, $this->estimateTask(...), [
                'agent' => ['type' => 'string', 'required' => true, 'maxLength' => 191, 'pattern' => '^'.RestRoute::AGENT.'\z'],
                'inputs' => ['type' => 'object', 'default' => []],
            ]);
        }

        if ($this->settings instanceof Closure) {
            $this->route->add(WP_REST_Server::CREATABLE, '/agents/(?P<id>'.RestRoute::AGENT.')/settings', Capability::ManageAgents, $this->changeSettings(...), [
                'enabled' => ['type' => ['boolean', 'null']],
                'schedule' => ['type' => ['string', 'null'], 'maxLength' => 64],
                'budget' => ['type' => ['object', 'null'], 'additionalProperties' => false, 'properties' => [
                    'run_micros' => ['type' => ['integer', 'null'], 'minimum' => 0],
                    'month_micros' => ['type' => ['integer', 'null'], 'minimum' => 0],
                ]],
                'approval' => ['type' => ['string', 'null'], 'enum' => [...array_map(static fn (ApprovalRequirement $case): string => $case->value, ApprovalRequirement::cases()), null]],
            ], $this->personOnly(...));
        }

        $comment = ['comment' => ['type' => 'string', 'maxLength' => 2000, 'default' => '']];

        $arguments = ['arguments' => ['type' => 'object']];

        foreach (['approve' => true, 'refuse' => false] as $verb => $approved) {
            $this->decision('/approvals/'.RestRoute::UUID.'/'.$verb, fn (WP_REST_Request $request): WP_REST_Response|WP_Error => $this->decideOn($request, $approved), $comment + ($approved ? $arguments : []));
        }

        if ($this->preview instanceof Closure) {
            $this->decision('/approvals/'.RestRoute::UUID.'/preview', $this->previewEdit(...), ['arguments' => ['type' => 'object', 'required' => true]]);
        }

        $this->decision('/runs/'.RestRoute::UUID.'/apply', $this->applyRun(...));
        $this->decision('/runs/'.RestRoute::UUID.'/undo', $this->undoRun(...));

        if ($this->cancel instanceof Closure) {
            $this->decision('/runs/'.RestRoute::UUID.'/cancel', $this->cancelRun(...));
        }
    }

    /**
     * @param  non-falsy-string  $path
     * @param  Closure(WP_REST_Request<array<string, mixed>>): (WP_REST_Response|WP_Error)  $answer
     * @param  array<string, array<string, mixed>>  $arguments
     */
    private function decision(string $path, Closure $answer, array $arguments = []): void
    {
        $this->route->add(WP_REST_Server::CREATABLE, $path, Capability::Approve, $answer, $arguments, $this->personOnly(...));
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
    private function changeSettings(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $agent = (string) $request['id'];

        if (! $this->settings instanceof Closure || ! $this->agents->has($agent)) {
            return RestRoute::notFound('There is no such agent.');
        }

        $budgets = $this->account->may(get_current_user_id(), Capability::ManageBudgets);
        $changes = [];

        foreach (AdminField::cases() as $field) {
            if (! $request->has_param($field->value)) {
                continue;
            }

            $value = $request[$field->value];

            if ($field === AdminField::Budget && ! $budgets) {
                return new WP_Error('adi_forbidden', 'You are not allowed to change a budget.', ['status' => 403]);
            }

            if ($field === AdminField::Schedule && is_string($value) && $value !== '' && ! isset(wp_get_schedules()[$value])) {
                return new WP_Error('adi_unknown_schedule', 'WP-Cron does not know this recurrence.', ['status' => 400]);
            }

            $changes[$field->value] = match (true) {
                $value === null => null,
                $field === AdminField::Enabled => (bool) $value,
                $field === AdminField::Schedule => (string) $value,
                $field === AdminField::Budget => $this->budget((array) $value),
                $field === AdminField::Approval => ApprovalRequirement::from((string) $value),
            };
        }

        try {
            ($this->settings)()->change($agent, $changes, get_current_user_id(), $budgets);
        } catch (InvalidAgentDefinitionException $error) {
            return new WP_Error('adi_setting_refused', $error->getMessage(), ['status' => 400]);
        }

        return new WP_REST_Response(['id' => $agent]);
    }

    /**
     * @param  array<array-key, mixed>  $value
     * @return array{perRun: Money|null, perMonth: Money|null}
     */
    private function budget(array $value): array
    {
        $money = static fn (mixed $micros): ?Money => is_numeric($micros) ? Money::micros((int) $micros) : null;

        return ['perRun' => $money($value['run_micros'] ?? null), 'perMonth' => $money($value['month_micros'] ?? null)];
    }

    /**
     * @param  WP_REST_Request<array<string, mixed>>  $request
     */
    private function task(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $agent = (string) $request['agent'];

        if (! $this->agents->has($agent)) {
            return RestRoute::notFound('There is no such agent.');
        }

        $user = get_current_user_id();
        // A key names one task of one person, so that a request sent twice starts one run.
        $occurrence = $request['key'] === null ? Uuid::v4() : $user.':'.$request['key'];

        try {
            $run = ($this->start)()->start($agent, Trigger::manual(), (array) $request['inputs'], $user, '', $occurrence, (bool) $request['dry_run']);
        } catch (AgentStoppedException $error) {
            return new WP_Error('adi_agent_stopped', $error->getMessage(), ['status' => 409]);
        } catch (InvalidAgentDefinitionException) {
            // Its message may name a class or a file: GET /agents shows it as invalid.
            return new WP_Error('adi_agent_invalid', 'This agent is declared wrong: it cannot be given a task.', ['status' => 409]);
        } catch (InvalidRunInputException $error) {
            return new WP_Error('adi_invalid_inputs', $error->getMessage(), ['status' => 400]);
        }

        if (! $run instanceof Run) {
            return new WP_Error('adi_duplicate_task', 'This task already has a run.', ['status' => 409]);
        }

        return new WP_REST_Response(['id' => $run->id, 'agent' => $run->agentId, 'status' => $run->status->value, 'dry_run' => $run->dryRun], 201);
    }

    /**
     * @param  WP_REST_Request<array<string, mixed>>  $request
     */
    private function estimateTask(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $agent = (string) $request['agent'];

        if (! $this->estimate instanceof Closure || ! $this->agents->has($agent)) {
            return RestRoute::notFound('There is no such agent.');
        }

        try {
            $estimate = ($this->estimate)()->estimate($agent, (array) $request['inputs']);
        } catch (InvalidAgentDefinitionException) {
            return new WP_Error('adi_agent_invalid', 'This agent is declared wrong: it cannot be given a task.', ['status' => 409]);
        }

        return new WP_REST_Response([
            'model' => $estimate->model === null ? null : $estimate->model->provider.'/'.$estimate->model->model,
            'call_micros' => $estimate->call?->micros,
            'run_cap_micros' => $estimate->cap?->micros,
            'average_run_micros' => $estimate->average?->micros,
        ]);
    }

    /**
     * @param  WP_REST_Request<array<string, mixed>>  $request
     */
    private function decideOn(WP_REST_Request $request, bool $approved): WP_REST_Response|WP_Error
    {
        $id = (string) $request['id'];

        if (! $this->approvals->find($id) instanceof Approval) {
            return RestRoute::notFound('There is no such approval request.');
        }

        try {
            $decide = ($this->decide)();
            $approved
                ? $decide->approve($id, get_current_user_id(), (string) $request['comment'], $request->has_param('arguments') ? (array) $request['arguments'] : null)
                : $decide->refuse($id, get_current_user_id(), (string) $request['comment']);
        } catch (ApprovalException $error) {
            return $this->denied($error);
        }

        return new WP_REST_Response(['id' => $id, 'approved' => $approved]);
    }

    /**
     * @param  WP_REST_Request<array<string, mixed>>  $request
     */
    private function previewEdit(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $id = (string) $request['id'];

        if (! $this->preview instanceof Closure || ! $this->approvals->find($id) instanceof Approval) {
            return RestRoute::notFound('There is no such approval request.');
        }

        /** @var array<string, mixed> $arguments */
        $arguments = (array) $request['arguments'];

        try {
            $changes = ($this->preview)()->preview($id, $arguments, get_current_user_id());
        } catch (ApprovalException $error) {
            return $this->denied($error);
        }

        return new WP_REST_Response(['changes' => $changes === null ? null : array_map(static fn (Change $change): array => [
            'type' => $change->type,
            'object_id' => $change->objectId,
            'before' => $change->before,
            'after' => $change->after,
        ], $changes)]);
    }

    /**
     * @param  WP_REST_Request<array<string, mixed>>  $request
     */
    private function applyRun(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $id = (string) $request['id'];

        if (! $this->runs->find($id) instanceof Run) {
            return RestRoute::notFound('There is no such run.');
        }

        try {
            $application = ($this->apply)()->apply($id, get_current_user_id());
        } catch (ApprovalException $error) {
            return $this->denied($error);
        } catch (ChangesetException|AgentStoppedException $error) {
            return new WP_Error('adi_not_applied', $error->getMessage(), ['status' => 409]);
        }

        return new WP_REST_Response([
            'applied' => $application->applied,
            'calls' => $application->calls,
            'complete' => $application->complete(),
            'error' => $application->error,
        ]);
    }

    /**
     * @param  WP_REST_Request<array<string, mixed>>  $request
     */
    private function undoRun(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $id = (string) $request['id'];

        if (! $this->runs->find($id) instanceof Run) {
            return RestRoute::notFound('There is no such run.');
        }

        try {
            $reversal = ($this->undo)()->undo($id, get_current_user_id());
        } catch (ApprovalException $error) {
            return $this->denied($error);
        } catch (ChangesetException $error) {
            return new WP_Error('adi_not_undone', $error->getMessage(), ['status' => 409]);
        }

        $describe = static fn (Unrestored $one): array => ['ability' => $one->ability, 'type' => $one->type, 'object_id' => $one->objectId, 'why' => $one->why];
        $body = [
            'restored' => $reversal->restored,
            'complete' => $reversal->complete(),
            'unrestored' => array_map($describe, $reversal->unrestored),
            'conflicts' => array_map($describe, $reversal->conflicts),
        ];

        // Nothing was written: the request failed as a whole.
        return $reversal->restored === 0 && $reversal->conflicts !== []
            ? new WP_Error('adi_conflict', 'Something changed since the run: nothing was undone.', ['status' => 409] + $body)
            : new WP_REST_Response($body);
    }

    /**
     * @param  WP_REST_Request<array<string, mixed>>  $request
     */
    private function cancelRun(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $id = (string) $request['id'];

        if (! $this->cancel instanceof Closure || ! $this->runs->find($id) instanceof Run) {
            return RestRoute::notFound('There is no such run.');
        }

        try {
            $run = ($this->cancel)()->cancel($id, get_current_user_id());
        } catch (ApprovalException $error) {
            return $this->denied($error);
        }

        return new WP_REST_Response(['id' => $run->id, 'status' => $run->status->value]);
    }

    private function denied(ApprovalException $error): WP_Error
    {
        return new WP_Error('adi_not_decided', $error->getMessage(), ['status' => $error->forbidden ? 403 : 409]);
    }
}
