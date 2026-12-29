<?php

declare(strict_types=1);

namespace Pollora\Adi\Testing;

use Closure;
use Pollora\Adi\AgentRegistry;
use Pollora\Adi\Domain\Port\PublicationCheck;
use Pollora\Adi\Domain\Port\ToolGateway;
use Pollora\Adi\Domain\Run\Run;
use Pollora\Adi\Domain\Tool\ToolCall;
use Pollora\Adi\Domain\Tool\ToolDefinition;
use Pollora\Adi\Domain\Tool\ToolEffect;
use Pollora\Adi\Domain\Tool\ToolResult;
use Pollora\Adi\Infrastructure\WordPress\AbilityToolGateway;
use Throwable;

/**
 * Abilities that never run: they answer what the test says, and remember each call.
 *
 * An ability registered on the site is described by its own annotations, whatever
 * the test says, so that a destructive one cannot pass for a harmless one.
 */
final class FakeToolGateway implements PublicationCheck, ToolGateway
{
    /** @var list<array{ability: string, arguments: array<string, mixed>, effect: ToolEffect, run: string}> */
    public array $calls = [];

    /** @var array<string, array{effect: ToolEffect, result: mixed, reversible: bool}> */
    private array $declared = [];

    /** @var array<string, ToolEffect> */
    private array $effects = [];

    /** @var array<string, bool|Closure> */
    private array $publishing = [];

    /**
     * @param  list<FakeUsageException>  $errors  Where a misuse is kept: a run swallows what its adapters throw.
     */
    public function __construct(private readonly AgentRegistry $agents, private array &$errors) {}

    /**
     * @param  mixed  $result  What the model reads back; a closure is given the arguments and returns it.
     * @param  bool  $reversible  False for a write the site could not undo: it then asks first.
     * @param  bool|Closure  $publishes  Whether a call publishes; a closure is given the arguments and tells.
     */
    public function declare(string $ability, ToolEffect $effect, mixed $result = null, bool $reversible = true, bool|Closure $publishes = false): void
    {
        $this->publishing[$ability] = $publishes;
        $this->declared[$ability] = ['effect' => $effect, 'result' => $result, 'reversible' => $reversible];
    }

    public function describe(array $abilities): array
    {
        $tools = [];

        foreach ($abilities as $ability) {
            $tool = $this->registered($ability)
                ?? (isset($this->declared[$ability]) ? new ToolDefinition($ability, $ability, effect: $this->declared[$ability]['effect'], reversible: $this->declared[$ability]['reversible']) : null);

            if (! $tool instanceof ToolDefinition) {
                throw $this->errors[] = FakeUsageException::undeclaredAbility($ability);
            }

            $this->effects[$ability] = $tool->effect;
            $tools[] = $tool;
        }

        return $tools;
    }

    public function execute(ToolCall $call, Run $run): ToolResult
    {
        $this->calls[] = ['ability' => $call->ability, 'arguments' => $call->arguments, 'effect' => $this->effects[$call->ability] ?? ToolEffect::Unknown, 'run' => $run->id];
        $result = $this->declared[$call->ability]['result'] ?? null;

        if ($result instanceof Closure) {
            try {
                $result = $result($call->arguments);
            } catch (Throwable $error) {
                throw $this->errors[] = FakeUsageException::resultFailed($call->ability, $error);
            }
        }

        return ToolResult::success($call, $result);
    }

    public function publishes(ToolCall $call, Run $run): bool
    {
        $publishes = $this->publishing[$call->ability] ?? false;

        if (! $publishes instanceof Closure) {
            return $publishes;
        }

        try {
            return (bool) $publishes($call->arguments);
        } catch (Throwable $error) {
            throw $this->errors[] = FakeUsageException::resultFailed($call->ability, $error);
        }
    }

    /**
     * The ability as the site describes it, when there is a site and it has it.
     */
    private function registered(string $ability): ?ToolDefinition
    {
        if (! function_exists('wp_has_ability') || ! wp_has_ability($ability)) {
            return null;
        }

        return (new AbilityToolGateway($this->agents))->describe([$ability])[0] ?? null;
    }
}
