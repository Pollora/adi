<?php

declare(strict_types=1);

namespace Pollora\Adi;

use Pollora\Adi\Domain\Agent\AgentDefinition;
use Pollora\Adi\Domain\Exception\AgentNotFoundException;
use Pollora\Adi\Domain\Exception\InvalidAgentDefinitionException;
use Pollora\Adi\Domain\Exception\UnknownAbilityException;
use Pollora\Adi\Domain\Port\ToolGateway;
use Pollora\Adi\Domain\Tool\ToolDefinition;

/**
 * The agents that can really run: declared, and with abilities that exist.
 *
 * Apart from the registry because the two are ready at different times: agents
 * are declared while WordPress loads, abilities are registered later, on
 * `wp_abilities_api_init`.
 */
final readonly class AgentCatalog
{
    /**
     * @param  AgentRegistry  $agents  What was declared.
     * @param  ToolGateway  $tools  Knows which abilities are registered.
     */
    public function __construct(private AgentRegistry $agents, private ToolGateway $tools) {}

    /**
     * The definition of an agent, once its abilities are known to exist.
     *
     * @throws AgentNotFoundException
     * @throws InvalidAgentDefinitionException When the agent could not run safely as declared.
     * @throws UnknownAbilityException
     */
    public function get(string $id): AgentDefinition
    {
        $agent = $this->agents->get($id);
        $registered = array_map(
            static fn (ToolDefinition $tool): string => $tool->ability,
            $this->tools->describe($agent->abilities),
        );
        $missing = array_values(array_diff($agent->abilities, $registered));

        if ($missing !== []) {
            throw UnknownAbilityException::usedBy($id, $missing);
        }

        return $agent;
    }

    /**
     * Every agent, checked.
     *
     * @return array<string, AgentDefinition> By id.
     *
     * @throws InvalidAgentDefinitionException When an agent could not run safely as declared.
     * @throws UnknownAbilityException
     */
    public function all(): array
    {
        $agents = [];

        foreach ($this->agents->ids() as $id) {
            $agents[$id] = $this->get($id);
        }

        return $agents;
    }
}
