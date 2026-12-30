<?php

declare(strict_types=1);

use Pollora\Adi\AgentBuilder;
use Pollora\Adi\AgentRegistry;
use Pollora\Adi\Application\ChangeSettings;
use Pollora\Adi\Application\StartRun;
use Pollora\Adi\Domain\Agent\AdminField;
use Pollora\Adi\Domain\Agent\AgentSettings;
use Pollora\Adi\Domain\Agent\ApprovalRequirement;
use Pollora\Adi\Domain\Agent\Trigger;
use Pollora\Adi\Domain\Exception\AgentStoppedException;
use Pollora\Adi\Domain\Exception\InvalidAgentDefinitionException;
use Pollora\Adi\Domain\Money;
use Pollora\Adi\Domain\Port\SettingsStore;
use Pollora\Adi\Tests\Fixtures\RunDoubles;

beforeEach(function (): void {
    $this->store = new class implements SettingsStore
    {
        /** @var array<string, AgentSettings> */
        public array $kept = [];

        public bool $broken = false;

        public function of(string $agentId): AgentSettings
        {
            return $this->broken ? throw InvalidAgentDefinitionException::unreadableSettings($agentId) : $this->kept[$agentId] ?? new AgentSettings;
        }

        public function save(string $agentId, AgentSettings $settings, int $userId): void
        {
            $this->kept[$agentId] = $settings;
            $this->broken = false;
        }
    };
    $this->agents = new AgentRegistry;
    $this->agents->useSettings($this->store);
    $declare = fn (string $id): AgentBuilder => (new AgentBuilder($id))->instructions('Write.')->uses('site/write')
        ->budget(perRun: 1, perMonth: 10)->on(Trigger::action('save_post'), Trigger::schedule('daily'));
    $this->agents->add($declare('open')->adminEditable(...AdminField::cases()));
    $this->agents->add($declare('locked'));
    $this->change = new ChangeSettings($this->agents, $this->store);
    $this->names = fn (string $id): array => array_map(static fn (Trigger $trigger): string => $trigger->name, $this->agents->triggersOf($id));
});

it('applies what the admin changed, and only that', function (): void {
    $this->change->change('open', [
        'budget' => ['perRun' => Money::of(2), 'perMonth' => null],
        'approval' => ApprovalRequirement::Writes,
        'schedule' => 'hourly',
    ], 1);
    $agent = $this->agents->get('open');

    expect($agent->budget->perRun?->micros)->toBe(2_000_000)
        ->and($agent->budget->perMonth)->toBeNull()
        ->and($agent->policy->approval)->toBe(ApprovalRequirement::Writes)
        ->and(($this->names)('open'))->toBe(['save_post', 'hourly'])
        ->and($agent->enabled)->toBeTrue()
        ->and($this->agents->declared('open')->budget->perRun?->micros)->toBe(1_000_000);

    $this->change->change('open', ['schedule' => '', 'budget' => null], 1);

    expect(($this->names)('open'))->toBe(['save_post'])
        ->and($this->agents->get('open')->budget->perMonth?->micros)->toBe(10_000_000)
        ->and($this->agents->get('open')->policy->approval)->toBe(ApprovalRequirement::Writes);
});

it('keeps locked what the code did not open, whatever was stored', function (): void {
    $this->store->kept['locked'] = new AgentSettings(false, 'hourly', ['perRun' => Money::of(50), 'perMonth' => null], ApprovalRequirement::Writes);
    $agent = $this->agents->get('locked');

    expect($agent->enabled)->toBeTrue()
        ->and($this->agents->isEnabled('locked'))->toBeTrue()
        ->and($agent->budget->perRun?->micros)->toBe(1_000_000)
        ->and($agent->policy->approval)->toBe(ApprovalRequirement::Minimum)
        ->and(($this->names)('locked'))->toBe(['save_post', 'daily'])
        ->and(fn () => $this->change->change('locked', ['enabled' => false], 1))->toThrow(InvalidAgentDefinitionException::class, 'does not let');
});

it('saves nothing that could not run', function (): void {
    expect(fn () => $this->change->change('open', ['budget' => ['perRun' => Money::of(5), 'perMonth' => Money::of(1)]], 1))
        ->toThrow(InvalidAgentDefinitionException::class)
        ->and($this->store->kept)->toBe([]);
});

it('starts nothing on an agent switched off', function (): void {
    $doubles = new RunDoubles;
    $start = new StartRun($this->agents, $doubles, $doubles, $doubles);
    $this->change->change('open', ['enabled' => false], 1);

    expect($this->agents->isEnabled('open'))->toBeFalse()
        ->and(($this->names)('open'))->toBe([])
        ->and(array_column($this->agents->get('open')->triggers, 'name'))->toBe(['save_post', 'daily'])
        ->and(fn () => $start->start('open', Trigger::manual()))->toThrow(AgentStoppedException::class);

    $this->change->change('open', ['enabled' => null], 1);

    expect($start->start('open', Trigger::manual()))->not->toBeNull();
});

it('does not run an agent whose settings cannot be read, until someone allowed starts over', function (): void {
    $this->store->broken = true;

    expect(fn () => $this->agents->get('open'))->toThrow(InvalidAgentDefinitionException::class)
        ->and(fn () => $this->change->change('open', ['enabled' => true], 1))->toThrow(InvalidAgentDefinitionException::class)
        ->and($this->agents->get('locked')->enabled)->toBeTrue();

    $this->change->change('open', ['enabled' => true], 1, mayReplaceUnreadable: true);

    expect($this->agents->get('open')->enabled)->toBeTrue();
});
