<?php

declare(strict_types=1);

namespace Pollora\Adi;

use Closure;
use Pollora\Adi\Attributes\Agent;
use Pollora\Adi\Attributes\AgentAttribute;
use Pollora\Adi\Domain\Agent\AgentDefinition;
use Pollora\Adi\Domain\Agent\Trigger;
use Pollora\Adi\Domain\Exception\AgentNotFoundException;
use Pollora\Adi\Domain\Exception\DuplicateAgentException;
use Pollora\Adi\Domain\Exception\InvalidAgentDefinitionException;
use Pollora\Adi\Domain\Port\SettingsStore;
use ReflectionAttribute;
use ReflectionClass;

/**
 * Every agent declared in code, from a class or with the fluent API.
 *
 * Declaring costs nothing: classes are loaded and closures called only when an
 * agent is read, and read again each time, so that a view or an option is
 * always current.
 */
final class AgentRegistry
{
    /** @var list<AgentBuilder> */
    private array $builders = [];

    /** @var array<class-string, true> */
    private array $classes = [];

    /** @var array<string, AgentBuilder|class-string<BaseAgent>>|null */
    private ?array $index = null;

    /** @var Closure(class-string<BaseAgent>): BaseAgent */
    private readonly Closure $make;

    private ?SettingsStore $settings = null;

    /**
     * @param  (Closure(class-string<BaseAgent>): BaseAgent)|null  $make  Creates an agent from its class, for instance through a container.
     */
    public function __construct(?Closure $make = null)
    {
        $this->make = $make ?? self::create(...);
    }

    /**
     * Apply what the admin changed to the agents that allow it. Call it before agents
     * are read, or what is read until then is as declared.
     */
    public function useSettings(?SettingsStore $settings): void
    {
        $this->settings = $settings;
    }

    /**
     * Add an agent described with the fluent API. It may still be completed afterwards.
     */
    public function add(AgentBuilder $agent): void
    {
        $this->builders[] = $agent;
        $this->index = null;
    }

    /**
     * Add an agent written as a class, without loading it. Adding it again changes nothing.
     *
     * @param  class-string  $class
     */
    public function addClass(string $class): void
    {
        $this->classes[$class] = true;
        $this->index = null;
    }

    /**
     * @return list<string> The ids, in the order the agents were declared, fluent ones first.
     *
     * @throws DuplicateAgentException
     * @throws InvalidAgentDefinitionException When a class is not an agent.
     */
    public function ids(): array
    {
        return array_keys($this->index());
    }

    /**
     * Whether an agent with this id was declared.
     *
     * @throws DuplicateAgentException
     * @throws InvalidAgentDefinitionException When a class is not an agent.
     */
    public function has(string $id): bool
    {
        return isset($this->index()[$id]);
    }

    /**
     * The definition of an agent, as it stands now, with what the admin changed.
     *
     * Whether its abilities exist is not checked here: see AgentCatalog.
     *
     * @throws AgentNotFoundException
     * @throws DuplicateAgentException
     * @throws InvalidAgentDefinitionException When the agent could not run safely as it stands.
     */
    public function get(string $id): AgentDefinition
    {
        $agent = $this->declared($id);

        if (! $this->settings instanceof SettingsStore || $agent->adminEditable === []) {
            return $agent;
        }

        return $this->settings->of($id)->apply($agent);
    }

    /**
     * The definition as the code gives it, without what the admin changed.
     *
     * @throws AgentNotFoundException
     * @throws DuplicateAgentException
     * @throws InvalidAgentDefinitionException When the agent could not run safely as declared.
     */
    public function declared(string $id): AgentDefinition
    {
        return $this->builder($id)->build();
    }

    /**
     * Whether the agent may work: false once the admin switched it off. Cheaper than
     * get(), and true of an agent that does not exist, which others say.
     *
     * @throws DuplicateAgentException
     * @throws InvalidAgentDefinitionException When the settings of the agent cannot be read.
     */
    public function isEnabled(string $id): bool
    {
        if (! $this->settings instanceof SettingsStore || ! $this->has($id)) {
            return true;
        }

        $editable = $this->builder($id)->declaredAdminEditable();

        return $editable === [] || ! $this->settings->of($id)->switchesOff($editable);
    }

    /**
     * What starts an agent. Cheaper than get(): its instructions are not rendered.
     *
     * @return list<Trigger>
     *
     * @throws AgentNotFoundException
     * @throws DuplicateAgentException
     * @throws InvalidAgentDefinitionException When a class is not an agent.
     */
    public function triggersOf(string $id): array
    {
        $builder = $this->builder($id);
        $triggers = $builder->declaredTriggers();
        $editable = $builder->declaredAdminEditable();

        if (! $this->settings instanceof SettingsStore || $editable === []) {
            return $triggers;
        }

        return $this->settings->of($id)->triggers($triggers, $editable);
    }

    private function builder(string $id): AgentBuilder
    {
        $agent = $this->index()[$id] ?? throw AgentNotFoundException::withId($id);

        return $agent instanceof AgentBuilder ? $agent : $this->read($agent);
    }

    /**
     * Create an agent whose constructor asks for nothing.
     *
     * @param  class-string<BaseAgent>  $class
     */
    private static function create(string $class): BaseAgent
    {
        return new $class;
    }

    /**
     * Where each id comes from.
     *
     * @return array<string, AgentBuilder|class-string<BaseAgent>>
     */
    private function index(): array
    {
        if ($this->index !== null) {
            return $this->index;
        }

        $index = [];

        foreach ($this->builders as $builder) {
            $index = $this->claim($index, $builder->id, $builder);
        }

        foreach (array_keys($this->classes) as $class) {
            if (! is_subclass_of($class, BaseAgent::class)) {
                throw InvalidAgentDefinitionException::notAnAgentClass($class, BaseAgent::class);
            }

            $index = $this->claim($index, $this->identity($class)->id, $class);
        }

        return $this->index = $index;
    }

    /**
     * Give an id to an agent, provided that no other has it.
     *
     * @param  array<string, AgentBuilder|class-string<BaseAgent>>  $index
     * @param  AgentBuilder|class-string<BaseAgent>  $agent
     * @return array<string, AgentBuilder|class-string<BaseAgent>>
     */
    private function claim(array $index, string $id, AgentBuilder|string $agent): array
    {
        if (isset($index[$id])) {
            throw DuplicateAgentException::for($id, $this->origin($index[$id]), $this->origin($agent));
        }

        $index[$id] = $agent;

        return $index;
    }

    /**
     * Where an agent was declared, in words that help to find it.
     *
     * @param  AgentBuilder|class-string<BaseAgent>  $agent
     */
    private function origin(AgentBuilder|string $agent): string
    {
        return $agent instanceof AgentBuilder ? 'Adi::agent()' : $agent;
    }

    /**
     * Turn a class into a builder: attributes first, then its own `configure()`.
     *
     * @param  class-string<BaseAgent>  $class
     */
    private function read(string $class): AgentBuilder
    {
        $identity = $this->identity($class);
        $agent = ($this->make)($class);
        $builder = (new AgentBuilder($identity->id))->label($identity->label)->instructions($agent->instructions(...));

        foreach ((new ReflectionClass($class))->getAttributes(AgentAttribute::class, ReflectionAttribute::IS_INSTANCEOF) as $attribute) {
            $attribute->newInstance()->applyTo($builder);
        }

        $agent->configure($builder);

        return $builder;
    }

    /**
     * The `#[Agent]` attribute of a class.
     *
     * @param  class-string<BaseAgent>  $class
     *
     * @throws InvalidAgentDefinitionException When the class has none.
     */
    private function identity(string $class): Agent
    {
        $attribute = (new ReflectionClass($class))->getAttributes(Agent::class)[0]
            ?? throw InvalidAgentDefinitionException::missingAgentAttribute($class);

        return $attribute->newInstance();
    }
}
