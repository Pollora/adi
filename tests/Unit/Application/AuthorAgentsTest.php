<?php

declare(strict_types=1);

use Pollora\Adi\AgentBuilder;
use Pollora\Adi\AgentRegistry;
use Pollora\Adi\Application\ExportAgent;
use Pollora\Adi\Domain\Agent\ApprovalRequirement;
use Pollora\Adi\Domain\Agent\AuthoredAgent;
use Pollora\Adi\Domain\Agent\TriggerType;
use Pollora\Adi\Domain\Exception\InvalidAgentDefinitionException;
use Pollora\Adi\Domain\Money;
use Pollora\Adi\Domain\Port\AuthoredAgentStore;

function authoredStore(AuthoredAgent ...$agents): AuthoredAgentStore
{
    return new class($agents) implements AuthoredAgentStore
    {
        /** @var array<string, AuthoredAgent|null> */
        public array $kept = [];

        public bool $broken = false;

        /** @param  array<AuthoredAgent>  $agents */
        public function __construct(array $agents)
        {
            foreach ($agents as $agent) {
                $this->kept[$agent->id] = $agent;
            }
        }

        public function all(): array
        {
            return $this->broken ? throw InvalidAgentDefinitionException::unreadableAgent('*') : $this->kept;
        }

        public function find(string $id): ?AuthoredAgent
        {
            return $this->kept[$id] ?? (array_key_exists($id, $this->kept) ? throw InvalidAgentDefinitionException::unreadableAgent($id) : null);
        }

        public function add(AuthoredAgent $agent, int $userId): void
        {
            $this->kept[$agent->id] = $agent;
        }

        public function update(AuthoredAgent $agent, int $userId): void
        {
            $this->kept[$agent->id] = $agent;
        }

        public function delete(string $id): void
        {
            unset($this->kept[$id]);
        }
    };
}

function authored(string $id = 'writer', string $instructions = 'Write.', string $schedule = ''): AuthoredAgent
{
    return new AuthoredAgent($id, 'Writer', $instructions, ['site/write'], perRun: Money::of(1), perMonth: Money::of(5), schedule: $schedule);
}

it('lets the code win over an agent of the admin with the same id', function (): void {
    $agents = new AgentRegistry;
    $agents->add((new AgentBuilder('writer'))->instructions('From the code.'));
    $agents->useAuthored(authoredStore(authored(), authored('other')));

    expect($agents->ids())->toBe(['writer', 'other'])
        ->and($agents->get('writer')->instructions)->toBe('From the code.')
        ->and($agents->isAuthored('writer'))->toBeFalse()
        ->and($agents->isAuthored('other'))->toBeTrue()
        ->and($agents->shadowed())->toBe(['writer']);
});

it('asks a person before every write of an agent of the admin', function (): void {
    $agents = new AgentRegistry;
    $agents->useAuthored(authoredStore(authored(schedule: 'daily')));
    $agent = $agents->get('writer');

    expect($agent->policy->approval)->toBe(ApprovalRequirement::Writes)
        ->and(array_map(static fn ($trigger) => $trigger->type, $agents->triggersOf('writer')))->toBe([TriggerType::Manual, TriggerType::Schedule]);
});

it('keeps code agents when those of the admin cannot be listed, and names a broken one', function (): void {
    $store = authoredStore(authored());
    $store->kept['bad'] = null;
    $agents = new AgentRegistry;
    $agents->add((new AgentBuilder('coded'))->instructions('Code.'));
    $agents->useAuthored($store);

    expect($agents->ids())->toBe(['coded', 'writer', 'bad'])
        ->and(fn () => $agents->get('bad'))->toThrow(InvalidAgentDefinitionException::class);

    $store->broken = true;
    $agents->forgetAuthored();

    expect($agents->ids())->toBe(['coded']);
});

it('exports PHP that declares the same agent, whatever was typed', function (): void {
    $typed = "Say \"hi\" to o'Brien, keep \$price, not ?> nor <?php echo 1; ?>\nand a second line \\ end";
    $agents = new AgentRegistry;
    $agents->useAuthored(authoredStore(authored('writer', $typed, 'daily')));
    $definition = $agents->get('writer');

    $code = ExportAgent::php($definition, ['edit_posts', "no\nway"]);
    preg_match('/    Adi::agent.*?;\n/s', $code, $declaration);

    expect($code)->toContain('// The user of this agent needs: edit_posts.')
        ->and(token_get_all($code, TOKEN_PARSE))->not->toBeEmpty();

    $rebuilt = eval(
        'use Pollora\Adi\AgentBuilder; use Pollora\Adi\Domain\Agent\{AdminField, DataSensitivity, ModelTier, Trigger};'
        .'return '.str_replace('Adi::agent(\'writer\')', '(new AgentBuilder(\'writer\'))', trim($declaration[0]))
    );

    expect($rebuilt->build())->toEqual($definition);
});
