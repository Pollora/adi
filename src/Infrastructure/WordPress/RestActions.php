<?php

declare(strict_types=1);

namespace Pollora\Adi\Infrastructure\WordPress;

use Closure;
use Pollora\Adi\AgentRegistry;
use Pollora\Adi\Application\ApplyChangeset;
use Pollora\Adi\Application\CancelRun;
use Pollora\Adi\Application\DecideApproval;
use Pollora\Adi\Application\EstimateTask;
use Pollora\Adi\Application\StartRun;
use Pollora\Adi\Application\UndoRun;
use Pollora\Adi\Domain\Access\Capability;
use Pollora\Adi\Domain\Agent\Trigger;
use Pollora\Adi\Domain\Approval\Approval;
use Pollora\Adi\Domain\Change\Unrestored;
use Pollora\Adi\Domain\Exception\AgentStoppedException;
use Pollora\Adi\Domain\Exception\ApprovalException;
use Pollora\Adi\Domain\Exception\ChangesetException;
use Pollora\Adi\Domain\Exception\InvalidAgentDefinitionException;
use Pollora\Adi\Domain\Exception\InvalidRunInputException;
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

    /**
     * @param  Closure(): StartRun  $start
     * @param  Closure(): DecideApproval  $decide
     * @param  Closure(): ApplyChangeset  $apply
     * @param  Closure(): UndoRun  $undo
     * @param  bool  $applicationPasswordsMayDecide  Let an integration approve, apply and undo.
     * @param  (Closure(): CancelRun)|null  $cancel  Without it, there is no route to cancel.
     * @param  (Closure(): EstimateTask)|null  $estimate  Without it, there is no route to price a task.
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

        $comment = ['comment' => ['type' => 'string', 'maxLength' => 2000, 'default' => '']];

        foreach (['approve' => true, 'refuse' => false] as $verb => $approved) {
            $this->decision('/approvals/'.RestRoute::UUID.'/'.$verb, fn (WP_REST_Request $request): WP_REST_Response|WP_Error => $this->decideOn($request, $approved), $comment);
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
        $this->route->add(WP_REST_Server::CREATABLE, $path, Capability::Approve, $answer, $arguments, fn (): true|WP_Error => $this->applicationPasswordsMayDecide || rest_get_authenticated_app_password() === null
            ? true
            : new WP_Error('adi_person_required', 'This is decided by a person signed in to the site, not with an application password.', ['status' => 403]));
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
                ? $decide->approve($id, get_current_user_id(), (string) $request['comment'])
                : $decide->refuse($id, get_current_user_id(), (string) $request['comment']);
        } catch (ApprovalException $error) {
            return $this->denied($error);
        }

        return new WP_REST_Response(['id' => $id, 'approved' => $approved]);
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
