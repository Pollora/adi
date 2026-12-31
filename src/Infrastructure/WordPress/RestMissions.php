<?php

declare(strict_types=1);

namespace Pollora\Adi\Infrastructure\WordPress;

use Closure;
use Pollora\Adi\Application\DecideMission;
use Pollora\Adi\Application\StartMission;
use Pollora\Adi\Application\UndoMission;
use Pollora\Adi\Domain\Access\Capability;
use Pollora\Adi\Domain\Change\Reversal;
use Pollora\Adi\Domain\Exception\AgentStoppedException;
use Pollora\Adi\Domain\Exception\InvalidAgentDefinitionException;
use Pollora\Adi\Domain\Exception\MissionException;
use Pollora\Adi\Domain\Mission\MissionDefinition;
use Pollora\Adi\Domain\Mission\MissionRun;
use Pollora\Adi\Domain\Mission\MissionStep;
use Pollora\Adi\Domain\Mission\StepState;
use Pollora\Adi\Domain\Port\MissionStore;
use Pollora\Adi\Domain\Port\RunJournal;
use Pollora\Adi\Domain\Port\RunStore;
use Pollora\Adi\Domain\Run\Run;
use Pollora\Adi\Domain\Run\RunEventType;
use Pollora\Adi\Infrastructure\Missions\MermaidDiagram;
use Pollora\Adi\MissionRegistry;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * The missions over REST, under adi/v1. Reading takes adi_view, starting adi_run_tasks,
 * deciding, cancelling and undoing adi_approve and a signed in person. What the steps
 * were given and answered is shown to approvers only.
 */
final class RestMissions
{
    private const int PAGE_LIMIT = 100;

    private const string STEP = '(?P<step>[a-z0-9]+(?:-[a-z0-9]+)*)';

    private readonly RestRoute $route;

    private readonly MermaidDiagram $diagram;

    /**
     * Each use case is built only when a request asks for it.
     *
     * @param  Closure(): StartMission  $start
     * @param  Closure(): DecideMission  $decide
     * @param  Closure(): UndoMission  $undo
     * @param  bool  $redacted  As the retention of the runs: no content is then shown.
     * @param  RunJournal|null  $journal  To say which actions of a step failed; without it, none are said to have.
     */
    public function __construct(
        private readonly MissionRegistry $missions,
        private readonly MissionStore $store,
        private readonly RunStore $runs,
        private readonly Closure $start,
        private readonly Closure $decide,
        private readonly Closure $undo,
        private readonly bool $redacted = false,
        private readonly bool $applicationPasswordsMayDecide = false,
        private readonly AgentAccount $account = new AgentAccount,
        private readonly ?RunJournal $journal = null,
    ) {
        $this->route = new RestRoute($account);
        $this->diagram = new MermaidDiagram;
    }

    /**
     * Call once when your code boots, in every request.
     */
    public function register(): void
    {
        $this->route->onInit($this->routes(...));
    }

    private function routes(): void
    {
        $mission = '/missions/(?P<mission>[a-z0-9]+(?:-[a-z0-9]+)*)';
        $run = '/mission-runs/'.RestRoute::UUID;

        $this->route->add(WP_REST_Server::READABLE, '/missions', Capability::View, $this->declared(...));
        $this->route->add(WP_REST_Server::READABLE, $mission.'/diagram', Capability::View, $this->declaredDiagram(...));
        $this->route->add(WP_REST_Server::CREATABLE, $mission.'/start', Capability::RunTasks, $this->begin(...), ['dry_run' => ['type' => 'boolean', 'default' => false]]);
        $this->route->add(WP_REST_Server::READABLE, '/mission-runs', Capability::View, $this->list(...), [
            'page' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100_000, 'default' => 1],
            'per_page' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::PAGE_LIMIT, 'default' => 20],
        ]);
        $this->route->add(WP_REST_Server::READABLE, $run, Capability::View, $this->show(...));

        foreach (['approve' => true, 'refuse' => false] as $verb => $approved) {
            $this->decision($run.'/checkpoints/'.self::STEP.'/'.$verb, fn (WP_REST_Request $request): MissionRun => ($this->decide)()->decide((string) $request['id'], (string) $request['step'], $approved, get_current_user_id()));
        }

        $this->decision($run.'/cancel', fn (WP_REST_Request $request): MissionRun => ($this->decide)()->cancel((string) $request['id'], get_current_user_id()));
        $this->route->add(WP_REST_Server::CREATABLE, $run.'/undo', Capability::Approve, $this->takeBack(...), [], $this->personOnly(...));
    }

    /**
     * @param  non-falsy-string  $path
     * @param  Closure(WP_REST_Request<array<string, mixed>>): MissionRun  $decide
     */
    private function decision(string $path, Closure $decide): void
    {
        $this->route->add(WP_REST_Server::CREATABLE, $path, Capability::Approve, function (WP_REST_Request $request) use ($decide): WP_REST_Response|WP_Error {
            if (! $this->store->find((string) $request['id']) instanceof MissionRun) {
                return RestRoute::notFound('There is no such mission run.');
            }

            try {
                return new WP_REST_Response($this->summary($decide($request)));
            } catch (MissionException $error) {
                return new WP_Error('adi_not_decided', $error->getMessage(), ['status' => 409]);
            }
        }, [], $this->personOnly(...));
    }

    private function personOnly(): true|WP_Error
    {
        return $this->applicationPasswordsMayDecide || rest_get_authenticated_app_password() === null
            ? true
            : new WP_Error('adi_person_required', 'This is decided by a person signed in to the site, not with an application password.', ['status' => 403]);
    }

    private function declared(): WP_REST_Response
    {
        return new WP_REST_Response([
            'missions' => array_values(array_map(fn (MissionDefinition $mission): array => [
                'id' => $mission->id,
                'label' => $mission->label,
                'steps' => array_map(static fn (MissionStep $step): array => ['id' => $step->id, 'kind' => $step->kind->value, 'label' => $step->label, 'agent' => $step->agent, 'after' => $step->after, 'question' => $step->question], $mission->steps),
                'diagram' => $this->diagram->of($mission->steps),
            ], $this->missions->all())),
            // Why a mission is missing names classes: for those who can act on it.
            'problems' => $this->account->may(get_current_user_id(), Capability::ManageAgents) ? $this->missions->problems() : [],
        ]);
    }

    /**
     * @param  WP_REST_Request<array<string, mixed>>  $request
     */
    private function declaredDiagram(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $mission = $this->missions->get((string) $request['mission']);

        return $mission instanceof MissionDefinition
            ? new WP_REST_Response(['mermaid' => $this->diagram->of($mission->steps)])
            : RestRoute::notFound('There is no such mission.');
    }

    /**
     * @param  WP_REST_Request<array<string, mixed>>  $request
     */
    private function begin(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $id = (string) $request['mission'];

        if (! $this->missions->get($id) instanceof MissionDefinition) {
            return RestRoute::notFound('There is no such mission.');
        }

        try {
            // Always in the name of who asks: their rights bound every run.
            $run = ($this->start)()->start($id, get_current_user_id(), (bool) $request['dry_run']);
        } catch (AgentStoppedException $error) {
            return new WP_Error('adi_agent_stopped', $error->getMessage(), ['status' => 409]);
        } catch (InvalidAgentDefinitionException) {
            return new WP_Error('adi_agent_invalid', 'An agent of this mission is declared wrong.', ['status' => 409]);
        }

        return new WP_REST_Response($this->summary($run), 201);
    }

    /**
     * @param  WP_REST_Request<array<string, mixed>>  $request
     */
    private function list(WP_REST_Request $request): WP_REST_Response
    {
        $size = (int) $request['per_page'];
        $response = new WP_REST_Response(array_map(
            // A mission reads as completed even when an action of one of its runs did not happen.
            fn (MissionRun $mission): array => $this->summary($mission) + ['failed_actions' => $this->failedActions($mission)],
            $this->store->latest($size, ((int) $request['page'] - 1) * $size),
        ));
        $total = $this->store->total();
        $response->header('X-WP-Total', (string) $total);
        $response->header('X-WP-TotalPages', (string) (int) ceil($total / $size));

        return $response;
    }

    /**
     * @param  WP_REST_Request<array<string, mixed>>  $request
     */
    private function show(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $mission = $this->store->find((string) $request['id']);

        if (! $mission instanceof MissionRun) {
            return RestRoute::notFound('There is no such mission run.');
        }

        $approver = $this->account->may(get_current_user_id(), Capability::Approve);
        $steps = array_values(array_map(function (StepState $step) use ($approver): array {
            $run = $step->runId === null ? null : $this->runs->find($step->runId);
            $shown = [
                'id' => $step->id,
                'kind' => $step->kind->value,
                'label' => $step->label,
                'agent' => $step->agent,
                'after' => $step->after,
                'question' => $step->question,
                'status' => $step->status->value,
                'run' => $run instanceof Run ? ['id' => $run->id, 'status' => $run->status->value, 'cost_micros' => $run->cost->micros] : null,
                'decided_by' => $step->decidedBy,
                // A run that ends well may still have failed to do something.
                'failures' => $run instanceof Run ? $this->failures($run->id, $approver) : [],
            ];

            if ($approver) {
                $shown['reason'] = $step->reason;
                $shown += $this->redacted ? [] : ['result' => $step->result];
            }

            return $shown;
        }, $mission->steps));

        return new WP_REST_Response($this->summary($mission) + ['steps' => $steps, 'diagram' => $this->diagram->of(array_values($mission->steps))]
            + ($approver ? ['reason' => $mission->reason] : []));
    }

    /**
     * The actions of a run that did not happen. Why is content: for approvers only,
     * and not on a redacted site.
     *
     * @return list<array{ability: string, label: string, error?: string}>
     */
    private function failures(string $runId, bool $approver): array
    {
        $failures = [];

        foreach ($this->journal?->of($runId) ?? [] as $event) {
            $error = $event->details['error'] ?? null;

            if ($event->type !== RunEventType::ToolCalled || ($error === null && ! isset($event->details['failed']))) {
                continue;
            }

            $name = is_string($event->details['ability'] ?? null) ? $event->details['ability'] : '';
            $ability = wp_has_ability($name) ? wp_get_ability($name) : null;
            $failure = ['ability' => $name, 'label' => $ability?->get_label() ?? $name];

            if ($approver && ! $this->redacted && is_string($error)) {
                $failure['error'] = $error;
            }

            $failures[] = $failure;
        }

        return $failures;
    }

    private function failedActions(MissionRun $mission): int
    {
        $count = 0;

        foreach ($mission->steps as $step) {
            $count += $step->runId === null ? 0 : count($this->failures($step->runId, false));
        }

        return $count;
    }

    /**
     * @return array<string, mixed>
     */
    private function summary(MissionRun $mission): array
    {
        $cost = 0;

        foreach ($mission->steps as $step) {
            $cost += $step->runId === null ? 0 : ($this->runs->find($step->runId)?->cost->micros ?? 0);
        }

        return [
            'id' => $mission->id,
            'mission' => $mission->missionId,
            'label' => $mission->label,
            'status' => $mission->status->value,
            'dry_run' => $mission->dryRun,
            'initiated_by' => $mission->initiatedBy,
            'cost_micros' => $cost,
            'done' => count(array_filter($mission->steps, static fn (StepState $step): bool => $step->status->value === 'done')),
            'total' => count($mission->steps),
            'created_at' => $mission->createdAt->format(DATE_ATOM),
            'changed_at' => $mission->changedAt->format(DATE_ATOM),
        ];
    }

    /**
     * @param  WP_REST_Request<array<string, mixed>>  $request
     */
    private function takeBack(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $id = (string) $request['id'];

        if (! $this->store->find($id) instanceof MissionRun) {
            return RestRoute::notFound('There is no such mission run.');
        }

        try {
            $undone = ($this->undo)()->undo($id, get_current_user_id());
        } catch (MissionException $error) {
            return new WP_Error('adi_not_undone', $error->getMessage(), ['status' => 409]);
        }

        $steps = [];
        $complete = true;

        foreach ($undone as $step => $reversal) {
            $whole = $reversal instanceof Reversal && $reversal->complete();
            $complete = $complete && $whole;
            $steps[] = ['step' => $step, 'complete' => $whole] + ($reversal instanceof Reversal
                ? ['restored' => $reversal->restored, 'not_restored' => count($reversal->unrestored) + count($reversal->conflicts)]
                : ['why' => $reversal]);
        }

        return new WP_REST_Response(['complete' => $complete, 'steps' => $steps]);
    }
}
