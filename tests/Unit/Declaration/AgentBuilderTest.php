<?php

declare(strict_types=1);

use Pollora\Adi\AgentBuilder;
use Pollora\Adi\Domain\Agent\AdminField;
use Pollora\Adi\Domain\Agent\AgentDefinition;
use Pollora\Adi\Domain\Agent\ApprovalRequirement;
use Pollora\Adi\Domain\Agent\DataSensitivity;
use Pollora\Adi\Domain\Agent\ModelTier;
use Pollora\Adi\Domain\Agent\OnExceed;
use Pollora\Adi\Domain\Agent\Trigger;
use Pollora\Adi\Domain\Exception\InvalidAgentDefinitionException;
use Pollora\Adi\Domain\Money;

it('builds the same definition as the domain when little is said', function (): void {
    expect((new AgentBuilder('seo-writer'))->instructions('Write titles.')->build())
        ->toEqual(new AgentDefinition('seo-writer', 'Write titles.'));
});

it('reads its instructions each time it is built', function (): void {
    $calls = 0;
    $agent = (new AgentBuilder('seo-writer'))->instructions(function () use (&$calls): string {
        return 'Call '.++$calls;
    });

    expect($calls)->toBe(0)
        ->and([$agent->build()->instructions, $agent->build()->instructions])->toBe(['Call 1', 'Call 2']);
});

it('refuses an agent without instructions', function (): void {
    expect(fn (): AgentDefinition => (new AgentBuilder('seo-writer'))->build())
        ->toThrow(InvalidAgentDefinitionException::class, 'no instructions');
});

it('adds up lists, each value once', function (): void {
    $agent = (new AgentBuilder('seo-writer'))
        ->instructions('Write titles.')
        ->uses('core/read-content')
        ->uses('core/read-content', 'core/read-terms')
        ->on(Trigger::manual(), Trigger::schedule('daily'))
        ->on(Trigger::schedule('daily'))
        ->adminEditable(AdminField::Budget)
        ->adminEditable(AdminField::Budget, AdminField::Enabled)
        ->build();

    expect($agent->abilities)->toBe(['core/read-content', 'core/read-terms'])
        ->and($agent->triggers)->toHaveCount(2)
        ->and($agent->adminEditable)->toBe([AdminField::Budget, AdminField::Enabled]);
});

it('keeps what an argument left out does not mention', function (): void {
    $agent = (new AgentBuilder('seo-writer'))
        ->instructions('Write titles.')
        ->profile(ModelTier::Expert, DataSensitivity::Personal, true, 8000, true)
        ->profile(ModelTier::Small)
        ->budget(0.5, 10, OnExceed::Downgrade)
        ->budget(perMonth: Money::of(20))
        ->limits(5, 60, 1000)
        ->limits(maxSeconds: 90)
        ->build();

    expect($agent->profile->tier)->toBe(ModelTier::Small)
        ->and($agent->profile->sensitivity)->toBe(DataSensitivity::Personal)
        ->and($agent->profile->vision)->toBeTrue()
        ->and($agent->profile->minContextTokens)->toBe(8000)
        ->and($agent->profile->interactive)->toBeTrue()
        ->and($agent->budget->perRun?->micros)->toBe(500_000)
        ->and($agent->budget->perMonth?->micros)->toBe(20_000_000)
        ->and($agent->budget->onExceed)->toBe(OnExceed::Downgrade)
        ->and($agent->policy->limits->maxSteps)->toBe(5)
        ->and($agent->policy->limits->maxSeconds)->toBe(90)
        ->and($agent->policy->limits->maxContextTokens)->toBe(1000);
});

it('asks approval for every write, or for the abilities it names', function (array $abilities, ApprovalRequirement $approval): void {
    $policy = (new AgentBuilder('seo-writer'))
        ->instructions('Write titles.')
        ->uses('acme/publish')
        ->requiresApproval(...$abilities)
        ->build()
        ->policy;

    expect($policy->approval)->toBe($approval)
        ->and($policy->approvalFor)->toBe($abilities);
})->with([
    'every write' => [[], ApprovalRequirement::Writes],
    'one ability' => [['acme/publish'], ApprovalRequirement::Minimum],
]);

it('does not loosen an approval on every write by naming one ability', function (): void {
    $policy = (new AgentBuilder('seo-writer'))
        ->instructions('Write titles.')
        ->uses('acme/publish')
        ->requiresApproval()
        ->requiresApproval('acme/publish')
        ->build()
        ->policy;

    expect($policy->approval)->toBe(ApprovalRequirement::Writes);
});

it('may only simulate', function (bool $dryRun): void {
    expect((new AgentBuilder('seo-writer'))->instructions('Write titles.')->dryRun($dryRun)->build()->policy->dryRun)->toBe($dryRun);
})->with([true, false]);

it('refuses to answer with a class that does not exist', function (): void {
    expect(fn (): AgentBuilder => (new AgentBuilder('seo-writer'))->output('App\\Missing'))
        ->toThrow(InvalidAgentDefinitionException::class, 'App\\Missing');
});
