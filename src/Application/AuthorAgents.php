<?php

declare(strict_types=1);

namespace Pollora\Adi\Application;

use Closure;
use Pollora\Adi\AgentRegistry;
use Pollora\Adi\Domain\Agent\AgentSettings;
use Pollora\Adi\Domain\Agent\AuthoredAgent;
use Pollora\Adi\Domain\Agent\DataSensitivity;
use Pollora\Adi\Domain\Agent\ModelTier;
use Pollora\Adi\Domain\Exception\AuthoringException;
use Pollora\Adi\Domain\Exception\InvalidAgentDefinitionException;
use Pollora\Adi\Domain\Money;
use Pollora\Adi\Domain\Port\AbilityCatalog;
use Pollora\Adi\Domain\Port\AgentRights;
use Pollora\Adi\Domain\Port\AuthoredAgentStore;
use Pollora\Adi\Domain\Port\SettingsStore;
use Pollora\Adi\Domain\Tool\OfferedAbility;

/**
 * Creates, changes and removes the agents of the admin. The caller has checked that
 * this person may manage agents.
 *
 * An agent never holds a right the person saving it does not have: it may work on a
 * schedule, with nobody's rights to bound it but its own.
 *
 * @phpstan-type Draft array{label: string, instructions: string, abilities: list<string>, tier: ModelTier, sensitivity: DataSensitivity, per_run: Money|null, per_month: Money|null, schedule: string}
 */
final readonly class AuthorAgents
{
    /** Room left for the prefix of the login of its user. */
    private const int ID_LENGTH = 40;

    /**
     * @param  (Closure(string): string)|null  $plain  Turns a name into plain letters, such as remove_accents().
     * @param  bool  $allowed  False locks creating and changing: agents then come from code.
     */
    public function __construct(
        private AgentRegistry $agents,
        private AuthoredAgentStore $store,
        private AbilityCatalog $abilities,
        private AgentRights $rights,
        private SettingsStore $settings,
        private StopAgents $stop,
        private bool $allowed,
        private ?Closure $plain = null,
    ) {}

    public function allowed(): bool
    {
        return $this->allowed;
    }

    /**
     * @param  Draft  $draft
     * @param  bool  $mayBudget  Without the right on budgets, the agent is created unable to spend.
     *
     * @throws AuthoringException
     * @throws InvalidAgentDefinitionException
     */
    public function create(array $draft, int $userId, bool $mayBudget): AuthoredAgent
    {
        $this->open();
        $capabilities = $this->capabilities($draft['abilities'], $userId);
        $agent = $this->agent(
            $this->freeId($draft['label']),
            $draft,
            $mayBudget ? $draft['per_run'] : null,
            $mayBudget ? $draft['per_month'] : Money::zero(),
        );

        $this->store->add($agent, $userId);
        $this->agents->forgetAuthored();
        $this->rights->grant($agent->id, $capabilities);

        return $agent;
    }

    /**
     * @param  Draft  $draft
     * @param  bool  $mayBudget  Without the right on budgets, its caps stay as they are.
     *
     * @throws AuthoringException
     * @throws InvalidAgentDefinitionException
     */
    public function update(string $id, array $draft, int $userId, bool $mayBudget): AuthoredAgent
    {
        $this->open();

        if (! $this->agents->isAuthored($id)) {
            throw AuthoringException::unknownAgent($id);
        }

        $known = $this->store->find($id) ?? throw AuthoringException::unknownAgent($id);
        $capabilities = $this->capabilities($draft['abilities'], $userId);
        $agent = $this->agent(
            $id,
            $draft,
            $mayBudget ? $draft['per_run'] : $known->perRun,
            $mayBudget ? $draft['per_month'] : $known->perMonth,
        );

        $this->store->update($agent, $userId);
        $this->agents->forgetAuthored();
        $this->rights->grant($id, $capabilities);

        return $agent;
    }

    /**
     * Remove an agent of the admin, locked or not: its waiting runs are cancelled and
     * the rights given to it taken back. Its past runs stay. One the code now declares
     * only loses its copy of the admin.
     *
     * @throws AuthoringException
     */
    public function delete(string $id, int $userId): void
    {
        if (in_array($id, $this->agents->shadowed(), true)) {
            $this->store->delete($id);
            $this->agents->forgetAuthored();

            return;
        }

        if (! $this->agents->isAuthored($id)) {
            throw AuthoringException::unknownAgent($id);
        }

        try {
            // While the agent is still there: this is what cancels what waits.
            $this->stop->stop($id);
        } catch (InvalidAgentDefinitionException) {
            // One that cannot be read never ran.
        }

        $this->store->delete($id);
        $this->agents->forgetAuthored();

        if ($this->rights->exists($id)) {
            $this->rights->grant($id, []);
        }

        $this->settings->save($id, new AgentSettings, $userId);
        $this->stop->resume($id);
    }

    private function open(): void
    {
        if (! $this->allowed) {
            throw AuthoringException::locked();
        }
    }

    /**
     * The rights the abilities ask for, once they are offered and this person holds them.
     *
     * @param  list<string>  $abilities
     * @return list<string>
     */
    private function capabilities(array $abilities, int $userId): array
    {
        $offered = array_column(array_map(static fn (OfferedAbility $one): array => [$one->name, $one->capabilities], $this->abilities->offered()), 1, 0);
        $needed = [];

        foreach ($abilities as $ability) {
            $needed = [...$needed, ...$offered[$ability] ?? throw AuthoringException::notOffered($ability)];
        }

        $needed = array_values(array_unique($needed));
        $missing = $this->rights->missing($userId, $needed);

        return $missing === [] ? $needed : throw AuthoringException::beyondYourRights($missing);
    }

    /**
     * @param  Draft  $draft
     */
    private function agent(string $id, array $draft, ?Money $perRun, ?Money $perMonth): AuthoredAgent
    {
        return new AuthoredAgent(
            $id,
            trim($draft['label']),
            trim($draft['instructions']),
            array_values(array_unique($draft['abilities'])),
            $draft['tier'],
            $draft['sensitivity'],
            $perRun,
            $perMonth,
            $draft['schedule'],
        );
    }

    /**
     * An id no agent has or had: a new one must not inherit the user, the spending or
     * the history of another.
     */
    private function freeId(string $label): string
    {
        $label = $this->plain instanceof Closure ? ($this->plain)($label) : $label;
        $base = trim(substr(trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($label)), '-'), 0, self::ID_LENGTH), '-');
        $base = $base === '' ? 'agent' : $base;
        $id = $base;
        $kept = $this->store->all();

        for ($next = 2; $this->agents->has($id) || array_key_exists($id, $kept) || $this->rights->exists($id); $next++) {
            $id = $base.'-'.$next;
        }

        return $id;
    }
}
