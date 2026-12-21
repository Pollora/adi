<?php

declare(strict_types=1);

use Pollora\Adi\Adi;
use Pollora\Adi\AgentBuilder;
use Pollora\Adi\AgentRegistry;
use Pollora\Adi\BaseAgent;
use Pollora\Adi\Domain\Agent\AdminField;
use Pollora\Adi\Domain\Agent\AgentDefinition;
use Pollora\Adi\Domain\Agent\DataSensitivity;
use Pollora\Adi\Domain\Agent\ModelTier;
use Pollora\Adi\Domain\Agent\OnExceed;
use Pollora\Adi\Domain\Agent\SecurityMode;
use Pollora\Adi\Domain\Agent\Trigger;
use Pollora\Adi\Domain\Exception\AgentNotFoundException;
use Pollora\Adi\Domain\Exception\DuplicateAgentException;
use Pollora\Adi\Domain\Exception\InvalidAgentDefinitionException;
use Pollora\Adi\Tests\Fixtures\Agents\AnotherTranslator;
use Pollora\Adi\Tests\Fixtures\Agents\Nameless;
use Pollora\Adi\Tests\Fixtures\Agents\NotAnAgent;
use Pollora\Adi\Tests\Fixtures\Agents\SeoTitle;
use Pollora\Adi\Tests\Fixtures\Agents\SeoWriter;
use Pollora\Adi\Tests\Fixtures\Agents\Translator;

afterEach(function (): void {
    Adi::useRegistry(null);
    SeoWriter::$monthlyBudget = 15;
});

it('gives the same definition for a class and for the fluent API', function (): void {
    $classes = new AgentRegistry;
    $classes->addClass(SeoWriter::class);

    Adi::agent('seo-writer')
        ->label('SEO writer')
        ->instructions(fn (): string => 'Write titles.')
        ->uses('core/read-content', 'pollora/update-post-meta', 'core/read-terms')
        ->profile(ModelTier::Expert, DataSensitivity::Public, vision: true, minContextTokens: 8000, interactive: true)
        ->budget(perRun: 0.10, perMonth: 15.00, onExceed: OnExceed::Downgrade)
        ->security(SecurityMode::PlanThenExecute)
        ->requiresApproval('pollora/update-post-meta')
        ->output(SeoTitle::class)
        ->adminEditable(AdminField::Enabled, AdminField::Budget)
        ->limits(maxSteps: 5)
        ->on(Trigger::schedule('daily'));

    expect($classes->get('seo-writer'))->toEqual(Adi::agents()->get('seo-writer'));
});

it('reads a class again each time, so that an option is always current', function (): void {
    $agents = new AgentRegistry;
    $agents->addClass(SeoWriter::class);
    $agents->get('seo-writer');

    SeoWriter::$monthlyBudget = 30;

    expect($agents->get('seo-writer')->budget->perMonth?->micros)->toBe(30_000_000);
});

it('completes an agent declared in several steps', function (): void {
    $agent = Adi::agent('translator')->instructions('Translate.');

    expect(Adi::agents()->get('translator')->abilities)->toBe([]);

    $agent->uses('core/read-content');

    expect(Adi::agents()->get('translator')->abilities)->toBe(['core/read-content']);
});

it('creates agents the way it is told to', function (): void {
    $agents = new AgentRegistry(fn (string $class): BaseAgent => new Translator('Spanish'));
    $agents->addClass(Translator::class);

    expect($agents->get('translator')->instructions)->toBe('Translate to Spanish.');
});

it('lists what was declared, including after it was first read', function (): void {
    $agents = new AgentRegistry;
    $agents->addClass(Translator::class);
    $agents->addClass(Translator::class);

    expect($agents->ids())->toBe(['translator'])
        ->and($agents->has('seo-writer'))->toBeFalse();

    $agents->add(new AgentBuilder('seo-writer'));

    expect($agents->ids())->toBe(['seo-writer', 'translator'])
        ->and($agents->has('seo-writer'))->toBeTrue();
});

it('says that an agent does not exist', function (): void {
    expect(fn (): AgentDefinition => (new AgentRegistry)->get('seo-writer'))
        ->toThrow(AgentNotFoundException::class, 'seo-writer');
});

it('refuses two classes with the same id, and names both', function (): void {
    $agents = new AgentRegistry;
    $agents->addClass(Translator::class);
    $agents->addClass(AnotherTranslator::class);

    expect(fn (): array => $agents->ids())
        ->toThrow(DuplicateAgentException::class, sprintf('by %s and by %s', Translator::class, AnotherTranslator::class));
});

it('refuses a fluent agent with the id of a class', function (): void {
    Adi::agents()->addClass(Translator::class);
    Adi::agent('translator');

    expect(fn (): array => Adi::agents()->ids())->toThrow(DuplicateAgentException::class, 'Adi::agent()');
});

it('refuses a class that is not an agent', function (string $class, string $reason): void {
    $agents = new AgentRegistry;
    $agents->addClass($class);

    expect(fn (): array => $agents->ids())->toThrow(InvalidAgentDefinitionException::class, $reason);
})->with([
    'another kind of class' => [NotAnAgent::class, 'does not extend'],
    'no id' => [Nameless::class, 'no #[Agent] attribute'],
]);
