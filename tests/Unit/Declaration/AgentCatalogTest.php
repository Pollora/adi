<?php

declare(strict_types=1);

use Pollora\Adi\AgentBuilder;
use Pollora\Adi\AgentCatalog;
use Pollora\Adi\AgentRegistry;
use Pollora\Adi\Domain\Agent\AgentDefinition;
use Pollora\Adi\Domain\Exception\UnknownAbilityException;
use Pollora\Adi\Domain\Port\ToolGateway;
use Pollora\Adi\Domain\Run\Run;
use Pollora\Adi\Domain\Tool\ToolCall;
use Pollora\Adi\Domain\Tool\ToolDefinition;
use Pollora\Adi\Domain\Tool\ToolResult;

/**
 * A site where only the given abilities are registered.
 */
function siteWith(string ...$registered): ToolGateway
{
    return new readonly class($registered) implements ToolGateway
    {
        /** @param  array<string>  $registered */
        public function __construct(private array $registered) {}

        public function describe(array $abilities): array
        {
            return array_map(
                static fn (string $ability): ToolDefinition => new ToolDefinition($ability, 'An ability.'),
                array_values(array_intersect($abilities, $this->registered)),
            );
        }

        public function execute(ToolCall $call, Run $run): ToolResult
        {
            return ToolResult::failure($call, 'Not needed here.');
        }
    };
}

beforeEach(function (): void {
    $this->agents = new AgentRegistry;
    $this->agents->add((new AgentBuilder('seo-writer'))->instructions('Write titles.')->uses('core/read-content', 'acme/publish'));
    $this->agents->add((new AgentBuilder('thinker'))->instructions('Think.'));
});

it('gives an agent whose abilities all exist', function (): void {
    $catalog = new AgentCatalog($this->agents, siteWith('core/read-content', 'acme/publish'));

    expect($catalog->get('seo-writer'))->toEqual($this->agents->get('seo-writer'))
        ->and(array_keys($catalog->all()))->toBe(['seo-writer', 'thinker']);
});

it('names the agent and every ability that is missing', function (): void {
    expect(fn (): AgentDefinition => (new AgentCatalog($this->agents, siteWith()))->get('seo-writer'))
        ->toThrow(UnknownAbilityException::class, 'Agent "seo-writer" uses abilities that are not registered: core/read-content, acme/publish.');
});

it('checks every agent when they are all read', function (): void {
    expect(fn (): array => (new AgentCatalog($this->agents, siteWith('core/read-content')))->all())
        ->toThrow(UnknownAbilityException::class, 'not registered: acme/publish.');
});
