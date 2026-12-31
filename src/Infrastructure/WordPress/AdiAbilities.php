<?php

declare(strict_types=1);

namespace Pollora\Adi\Infrastructure\WordPress;

use Closure;
use Pollora\Adi\AgentRegistry;
use Pollora\Adi\Application\CancelRun;
use Pollora\Adi\Application\DecideMission;
use Pollora\Adi\Application\StartMission;
use Pollora\Adi\Application\StartRun;
use Pollora\Adi\Domain\Access\Capability;
use Pollora\Adi\Domain\Agent\AgentDefinition;
use Pollora\Adi\Domain\Agent\Trigger;
use Pollora\Adi\Domain\Change\RecordedChange;
use Pollora\Adi\Domain\Exception\AgentStoppedException;
use Pollora\Adi\Domain\Exception\ApprovalException;
use Pollora\Adi\Domain\Exception\InvalidAgentDefinitionException;
use Pollora\Adi\Domain\Exception\InvalidRunInputException;
use Pollora\Adi\Domain\Exception\MissionException;
use Pollora\Adi\Domain\Mission\MissionRun;
use Pollora\Adi\Domain\Mission\MissionStatus;
use Pollora\Adi\Domain\Mission\StepState;
use Pollora\Adi\Domain\Model\MessageRole;
use Pollora\Adi\Domain\Port\ChangesetStore;
use Pollora\Adi\Domain\Port\ConversationStore;
use Pollora\Adi\Domain\Port\MissionStore;
use Pollora\Adi\Domain\Port\RunStore;
use Pollora\Adi\Domain\Run\Run;
use Pollora\Adi\Domain\Run\RunStatus;
use Pollora\Adi\Domain\Uuid;
use Pollora\Adi\MissionRegistry;
use Throwable;
use WP_Error;

/**
 * The `adi/*` abilities, through which an outside assistant hands work to agents, as
 * the person it is connected as.
 *
 * Nothing approves here: what waits for a person is decided in the admin. Each run
 * started this way draws from the envelope set aside for delegated work.
 *
 * `meta.oauth_scope` names the scope a token needs, for the server that exposes them
 * to enforce: adi knows nothing of tokens.
 */
final readonly class AdiAbilities
{
    public const string SCOPE = 'adi:run';

    /** What a person agrees to when they grant it: the agents write, within their rights. */
    private const string GRANTS = 'Give work to the agents of the site and stop it. They spend the budget of the site, and may change it within your rights and their approval rules.';

    private const string CATEGORY = 'adi';

    private const string WAITING = 'A person must decide in the admin of the site. It cannot be decided from here.';

    private const string PROPOSED = 'These changes were proposed and not made. A person applies them in the admin of the site.';

    /**
     * @param  Closure(): StartRun  $start
     * @param  Closure(): StartMission  $startMission
     * @param  Closure(): CancelRun  $cancel
     * @param  Closure(): DecideMission  $decideMission
     * @param  bool  $redacted  As the retention says: what a run handled is then never sent.
     */
    public function __construct(
        private AgentRegistry $agents,
        private MissionRegistry $missions,
        private RunStore $runs,
        private MissionStore $missionRuns,
        private ConversationStore $conversations,
        private ChangesetStore $changesets,
        private Closure $start,
        private Closure $startMission,
        private Closure $cancel,
        private Closure $decideMission,
        private bool $redacted = false,
        private AgentAccount $account = new AgentAccount,
    ) {}

    /**
     * Call once when your code boots, in every request and before `init`.
     */
    public function register(): void
    {
        add_action('wp_abilities_api_categories_init', $this->category(...));
        add_action('wp_abilities_api_init', $this->abilities(...));
    }

    private function category(): void
    {
        if (! wp_has_ability_category(self::CATEGORY)) {
            wp_register_ability_category(self::CATEGORY, ['label' => 'Agents', 'description' => 'Hand work to the agents of the site.']);
        }
    }

    private function abilities(): void
    {
        $id = ['id' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 64, 'description' => 'Id of a run, or of a mission run.']];
        $dryRun = ['dry_run' => ['type' => 'boolean', 'default' => false, 'description' => 'Only propose the changes, for a person to apply.']];

        $this->ability('list-agents', 'List agents and missions', 'The agents and missions that can be given work.', [], [], $this->list(...), [Capability::RunTasks], readonly: true);

        $this->ability('run-agent', 'Run an agent', 'Give a task to an agent. It runs in the background: follow it with adi/get-run.', [
            'agent' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 191, 'description' => 'Id of the agent.'],
            'inputs' => ['type' => 'object', 'default' => [], 'description' => 'What the agent works on.'],
            'key' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 100, 'description' => 'Names this task, so that asking twice starts one run.'],
        ] + $dryRun, ['agent'], $this->run(...), [Capability::RunTasks]);

        $this->ability('start-mission', 'Start a mission', 'Start a mission of several agents. It runs in the background: follow it with adi/get-run.', [
            'mission' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 64, 'description' => 'Id of the mission.'],
        ] + $dryRun, ['mission'], $this->mission(...), [Capability::RunTasks]);

        $this->ability('get-run', 'Read a run', 'Where a run or a mission run stands, what it cost, what it answered and what it proposes to change.', $id, ['id'], $this->get(...), [Capability::RunTasks, Capability::View], readonly: true);

        $this->ability('cancel-run', 'Cancel a run', 'Stop a run or a mission run that is queued, running or waiting. What it already wrote stays.', $id, ['id'], $this->stop(...), [Capability::RunTasks, Capability::Approve], destructive: true);
    }

    /**
     * @param  lowercase-string  $name
     * @param  array<string, array<string, mixed>>  $properties
     * @param  list<string>  $required
     * @param  Closure(array<array-key, mixed>): (array<string, mixed>|WP_Error)  $answer
     * @param  non-empty-list<Capability>  $any  One of these is enough.
     */
    private function ability(string $name, string $label, string $description, array $properties, array $required, Closure $answer, array $any, bool $readonly = false, bool $destructive = false): void
    {
        $name = AgentDefinition::OWN_ABILITIES.$name;

        // Two plugins may carry adi: the first to register is enough.
        if (wp_has_ability($name)) {
            return;
        }

        $schema = ['type' => 'object', 'additionalProperties' => false, 'default' => []];

        if ($properties !== []) {
            $schema['properties'] = $properties;
        }

        if ($required !== []) {
            $schema['required'] = $required;
        }

        wp_register_ability($name, [
            'label' => $label,
            'description' => $description,
            'category' => self::CATEGORY,
            'input_schema' => $schema,
            'permission_callback' => function () use ($any): bool {
                foreach ($any as $capability) {
                    if ($this->account->may(get_current_user_id(), $capability)) {
                        return true;
                    }
                }

                return false;
            },
            'execute_callback' => static function (mixed $input = []) use ($answer, $name): array|WP_Error {
                try {
                    return $answer(is_array($input) ? $input : []);
                } catch (Throwable $error) {
                    // A message may hold a query or a path: it goes to the log only.
                    error_log(sprintf('adi: ability %s failed (%s at %s:%d)', $name, $error::class, $error->getFile(), $error->getLine()));

                    return new WP_Error('adi_error', 'The request could not be answered.');
                }
            },
            'meta' => [
                'annotations' => ['readonly' => $readonly, 'destructive' => $destructive, 'idempotent' => $readonly || $destructive],
                'mcp' => ['public' => true],
                'oauth_scope' => self::SCOPE,
                'oauth_scope_description' => self::GRANTS,
                'show_in_rest' => false,
            ],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function list(): array
    {
        $agents = [];

        foreach ($this->agents->ids() as $id) {
            try {
                $agent = $this->agents->get($id);
            } catch (Throwable) {
                continue;
            }

            if ($this->agents->isEnabled($id)) {
                $agents[] = ['id' => $agent->id, 'label' => $agent->label, 'only_proposes' => $agent->policy->dryRun];
            }
        }

        $missions = [];

        foreach ($this->missions->all() as $mission) {
            $missions[] = ['id' => $mission->id, 'label' => $mission->label];
        }

        return ['agents' => $agents, 'missions' => $missions];
    }

    /**
     * @param  array<array-key, mixed>  $input
     * @return array<string, mixed>|WP_Error
     */
    private function run(array $input): array|WP_Error
    {
        $agent = (string) $input['agent'];

        if (! $this->agents->has($agent)) {
            return $this->notFound('There is no such agent.');
        }

        $user = get_current_user_id();
        // The same names as the REST route: one key starts one run, whichever way it is asked.
        $occurrence = isset($input['key']) ? $user.':'.$input['key'] : Uuid::v4();

        try {
            $run = ($this->start)()->start($agent, Trigger::manual(), (array) ($input['inputs'] ?? []), $user, '', $occurrence, (bool) ($input['dry_run'] ?? false), delegated: true);
        } catch (AgentStoppedException $error) {
            return new WP_Error('adi_agent_stopped', $error->getMessage());
        } catch (InvalidAgentDefinitionException) {
            return new WP_Error('adi_agent_invalid', 'This agent is declared wrong: it cannot be given a task.');
        } catch (InvalidRunInputException $error) {
            return new WP_Error('adi_invalid_inputs', $error->getMessage());
        }

        return $run instanceof Run
            ? ['id' => $run->id, 'status' => $run->status->value, 'dry_run' => $run->dryRun]
            : new WP_Error('adi_duplicate_task', 'This task already has a run.');
    }

    /**
     * @param  array<array-key, mixed>  $input
     * @return array<string, mixed>|WP_Error
     */
    private function mission(array $input): array|WP_Error
    {
        $id = (string) $input['mission'];

        if (! isset($this->missions->all()[$id])) {
            return $this->notFound('There is no such mission.');
        }

        try {
            $mission = ($this->startMission)()->start($id, get_current_user_id(), (bool) ($input['dry_run'] ?? false), delegated: true);
        } catch (AgentStoppedException $error) {
            return new WP_Error('adi_agent_stopped', $error->getMessage());
        }

        return ['id' => $mission->id, 'status' => $mission->status->value, 'dry_run' => $mission->dryRun];
    }

    /**
     * @param  array<array-key, mixed>  $input
     * @return array<string, mixed>|WP_Error
     */
    private function get(array $input): array|WP_Error
    {
        $id = (string) $input['id'];
        $run = $this->runs->find($id);

        if ($run instanceof Run) {
            return $this->sees($run->initiatedBy) ? $this->describe($run) : $this->notFound('There is no such run.');
        }

        $mission = $this->missionRuns->find($id);

        return $mission instanceof MissionRun && $this->sees($mission->initiatedBy)
            ? $this->describeMission($mission)
            : $this->notFound('There is no such run.');
    }

    /**
     * @param  array<array-key, mixed>  $input
     * @return array<string, mixed>|WP_Error
     */
    private function stop(array $input): array|WP_Error
    {
        $id = (string) $input['id'];
        $user = get_current_user_id();
        $approver = $this->account->may($user, Capability::Approve);

        try {
            if ($this->runs->find($id) instanceof Run) {
                $cancel = ($this->cancel)();
                $run = $approver ? $cancel->cancel($id, $user) : $cancel->cancelOwn($id, $user);

                return ['id' => $run->id, 'status' => $run->status->value];
            }

            if ($this->missionRuns->find($id) instanceof MissionRun) {
                $decide = ($this->decideMission)();
                $mission = $approver ? $decide->cancel($id, $user) : $decide->cancelOwn($id, $user);

                return ['id' => $mission->id, 'status' => $mission->status->value];
            }
        } catch (ApprovalException|MissionException) {
            return new WP_Error('adi_not_cancellable', 'This cannot be cancelled: it is over, or it is not yours.');
        }

        return $this->notFound('There is no such run.');
    }

    /**
     * Whether this person reads where it stands: it is theirs, or they follow every run.
     */
    private function sees(?int $initiatedBy): bool
    {
        $user = get_current_user_id();

        return $initiatedBy === $user || $this->account->may($user, Capability::View);
    }

    /**
     * Whether what it handled may be sent: theirs, or theirs to decide, and kept.
     */
    private function reads(?int $initiatedBy): bool
    {
        $user = get_current_user_id();

        return ! $this->redacted && ($initiatedBy === $user || $this->account->may($user, Capability::Approve));
    }

    /**
     * @return array<string, mixed>
     */
    private function describe(Run $run): array
    {
        $described = [
            'id' => $run->id,
            'agent' => $run->agentId,
            'status' => $run->status->value,
            'dry_run' => $run->dryRun,
            'cost_micros' => $run->cost->micros,
            'queued_at' => $run->queuedAt->format(DATE_ATOM),
            'changed_at' => $run->changedAt->format(DATE_ATOM),
        ];

        if ($run->status === RunStatus::AwaitingApproval) {
            $described['note'] = self::WAITING;
        }

        if (! $this->reads($run->initiatedBy)) {
            return $described;
        }

        $changes = array_map(static fn (RecordedChange $change): array => [
            'status' => $change->status->value,
            'ability' => $change->ability,
            'type' => $change->change?->type,
            'object_id' => $change->change?->objectId,
            'before' => $change->change?->before,
            'after' => $change->change?->after,
        ], $this->changesets->of($run->id));

        if ($run->dryRun && $changes !== [] && $run->status === RunStatus::Completed) {
            $described['note'] = self::PROPOSED;
        }

        return $described + ['reason' => $run->reason, 'result' => $this->answered($run), 'changes' => $changes];
    }

    /**
     * What the model said last, once the run ended well.
     */
    private function answered(Run $run): ?string
    {
        if ($run->status !== RunStatus::Completed) {
            return null;
        }

        foreach (array_reverse($this->conversations->of($run->id)) as $message) {
            if ($message->role === MessageRole::Model && $message->text !== '') {
                return $message->text;
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function describeMission(MissionRun $mission): array
    {
        $described = [
            'id' => $mission->id,
            'mission' => $mission->missionId,
            'status' => $mission->status->value,
            'dry_run' => $mission->dryRun,
            // Each step run by an agent can be read with its own run id.
            'steps' => array_values(array_map(static fn (StepState $step): array => [
                'id' => $step->id,
                'label' => $step->label,
                'status' => $step->status->value,
                'run' => $step->runId,
            ], $mission->steps)),
        ];

        if ($mission->status === MissionStatus::Waiting) {
            $described['note'] = self::WAITING;
        }

        return $this->reads($mission->initiatedBy) ? $described + ['reason' => $mission->reason] : $described;
    }

    private function notFound(string $message): WP_Error
    {
        return new WP_Error('adi_not_found', $message);
    }
}
