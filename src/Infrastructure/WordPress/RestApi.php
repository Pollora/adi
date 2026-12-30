<?php

declare(strict_types=1);

namespace Pollora\Adi\Infrastructure\WordPress;

use Closure;
use Pollora\Adi\AgentRegistry;
use Pollora\Adi\Domain\Access\Capability;
use Pollora\Adi\Domain\Agent\Trigger;
use Pollora\Adi\Domain\Approval\Approval;
use Pollora\Adi\Domain\Change\RecordedChange;
use Pollora\Adi\Domain\Port\ApprovalStore;
use Pollora\Adi\Domain\Port\ChangesetStore;
use Pollora\Adi\Domain\Port\RunJournal;
use Pollora\Adi\Domain\Port\RunReader;
use Pollora\Adi\Domain\Port\RunStore;
use Pollora\Adi\Domain\Run\Run;
use Pollora\Adi\Domain\Run\RunEvent;
use Pollora\Adi\Domain\Run\RunStatus;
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
        private RunStore&RunReader $runs,
        private RunJournal $journal,
        private ApprovalStore $approvals,
        private ChangesetStore $changesets,
        private AgentAccount $account = new AgentAccount,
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
        $this->read('/agents', Capability::View, $this->agents(...));
        $this->read('/agents/(?P<id>'.RestRoute::AGENT.')', Capability::View, $this->agent(...));
        $this->read('/runs', Capability::View, $this->runs(...), $this->paging() + [
            'agent' => ['type' => 'string', 'maxLength' => 191],
            'status' => ['type' => 'string', 'enum' => array_column(RunStatus::cases(), 'value')],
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

            return ['id' => $id, 'valid' => false];
        }

        return [
            'id' => $agent->id,
            'valid' => true,
            'label' => $agent->label,
            'abilities' => $agent->abilities,
            'dry_run' => $agent->policy->dryRun,
            'triggers' => array_map(static fn (Trigger $trigger): array => ['type' => $trigger->type->value, 'name' => $trigger->name], $agent->triggers),
        ];
    }

    /**
     * @param  WP_REST_Request<array<string, mixed>>  $request
     */
    private function runs(WP_REST_Request $request): WP_REST_Response
    {
        $agent = $request['agent'] === null ? null : (string) $request['agent'];
        $status = $request['status'] === null ? null : RunStatus::from((string) $request['status']);
        $perPage = (int) $request['per_page'];
        $total = $this->runs->count($agent, $status);
        $approver = $this->account->may(get_current_user_id(), Capability::Approve);
        $response = new WP_REST_Response(array_map(
            // A reason is content, like the inputs: it may quote what the run was given.
            fn (Run $run): array => $this->describeRun($run) + ($approver ? ['reason' => $run->reason] : []),
            $this->runs->page($agent, $status, $perPage, ((int) $request['page'] - 1) * $perPage),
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
            + ($approver ? ['inputs' => (object) $run->inputs, 'reason' => $run->reason] : [])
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
        return new WP_REST_Response(array_map(fn (Approval $approval): array => [
            'id' => $approval->id,
            'run' => $approval->runId,
            'agent' => $this->runs->find($approval->runId)?->agentId,
            'ability' => $approval->ability,
            'arguments' => (object) $approval->arguments,
            'requested_at' => $approval->requestedAt->format(DATE_ATOM),
        ], $this->approvals->pending((int) $request['per_page'])));
    }
}
