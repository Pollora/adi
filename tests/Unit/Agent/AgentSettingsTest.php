<?php

declare(strict_types=1);

use Pollora\Adi\Domain\Agent\AgentBudget;
use Pollora\Adi\Domain\Agent\DataSensitivity;
use Pollora\Adi\Domain\Agent\ModelTier;
use Pollora\Adi\Domain\Agent\RunLimits;
use Pollora\Adi\Domain\Agent\TaskProfile;
use Pollora\Adi\Domain\Agent\Trigger;
use Pollora\Adi\Domain\Agent\TriggerType;
use Pollora\Adi\Domain\Exception\InvalidAgentDefinitionException;
use Pollora\Adi\Domain\Money;

it('downgrades one tier at a time', function (ModelTier $tier, ?ModelTier $lower): void {
    expect($tier->lower())->toBe($lower);
})->with([
    [ModelTier::Expert, ModelTier::Standard],
    [ModelTier::Standard, ModelTier::Small],
    [ModelTier::Small, null],
]);

it('does not treat undeclared data as public', function (): void {
    expect((new TaskProfile)->sensitivity)->toBe(DataSensitivity::Internal);
});

it('refuses a negative context size', function (): void {
    expect(fn (): TaskProfile => new TaskProfile(minContextTokens: -1))->toThrow(InvalidAgentDefinitionException::class);
});

it('refuses a run budget above the monthly one', function (): void {
    expect(fn (): AgentBudget => new AgentBudget(Money::of(2), Money::of(1)))->toThrow(InvalidAgentDefinitionException::class);
});

it('accepts a run budget equal to the monthly one', function (): void {
    expect((new AgentBudget(Money::of(1), Money::of(1)))->perRun?->micros)->toBe(1_000_000);
});

it('refuses a run without a real cap', function (Closure $limits): void {
    expect($limits)->toThrow(InvalidAgentDefinitionException::class);
})->with([
    'steps' => fn (): RunLimits => new RunLimits(maxSteps: 0),
    'seconds' => fn (): RunLimits => new RunLimits(maxSeconds: 0),
    'context' => fn (): RunLimits => new RunLimits(maxContextTokens: 0),
    'concurrent' => fn (): RunLimits => new RunLimits(maxConcurrentRuns: 0),
]);

it('names what starts the agent', function (Trigger $trigger, TriggerType $type, string $name): void {
    expect([$trigger->type, $trigger->name])->toBe([$type, $name]);
})->with([
    [fn (): Trigger => Trigger::action('save_post'), TriggerType::Action, 'save_post'],
    [fn (): Trigger => Trigger::schedule('daily'), TriggerType::Schedule, 'daily'],
    [fn (): Trigger => Trigger::command('audit'), TriggerType::Command, 'audit'],
    [fn (): Trigger => Trigger::manual(), TriggerType::Manual, ''],
    [fn (): Trigger => Trigger::mission('refresh'), TriggerType::Mission, 'refresh'],
]);

it('refuses a trigger without a name', function (): void {
    expect(fn (): Trigger => Trigger::action(' '))->toThrow(InvalidAgentDefinitionException::class, 'action');
});
