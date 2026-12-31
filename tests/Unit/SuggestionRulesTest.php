<?php

declare(strict_types=1);

use Pollora\Adi\Application\ModelInsights;
use Pollora\Adi\Domain\Agent\ModelTier;
use Pollora\Adi\Domain\Insights\ModelFigures;
use Pollora\Adi\Domain\Insights\RunFacts;
use Pollora\Adi\Domain\Insights\Suggestion;
use Pollora\Adi\Domain\Insights\SuggestionRules;
use Pollora\Adi\Domain\Insights\SuggestionType;
use Pollora\Adi\Domain\Port\RunFactReader;
use Pollora\Adi\Domain\Run\RunEvent;
use Pollora\Adi\Domain\Run\RunEventType;

it('says only what enough cases support', function (ModelTier $tier, int $decisions, int $approved, array $types): void {
    $tiers = ['small' => ['p/s'], 'standard' => ['p/m'], 'expert' => ['p/l']];
    $model = $tiers[$tier->value][0];

    $said = (new SuggestionRules)->of('a', $tier, [new ModelFigures('a', $model, decisions: $decisions, approved: $approved)], $tiers);

    expect(array_map(static fn (Suggestion $one): SuggestionType => $one->type, $said))->toBe($types);
})->with([
    'too few' => [ModelTier::Standard, 19, 19, []],
    'nearly always approved' => [ModelTier::Standard, 100, 95, [SuggestionType::TrySmallerTier]],
    'nothing smaller to try' => [ModelTier::Small, 100, 97, [SuggestionType::HoldsUp]],
    'in between' => [ModelTier::Standard, 100, 80, []],
    'often refused' => [ModelTier::Standard, 100, 69, [SuggestionType::TryLargerTier]],
    'nothing larger to try' => [ModelTier::Expert, 100, 10, []],
]);

it('ignores a model the tier no longer holds, and names one that often fails', function (): void {
    $rules = new SuggestionRules;
    $old = new ModelFigures('a', 'p/old', calls: 50, failedCalls: 50, decisions: 50, approved: 50);
    $failing = new ModelFigures('a', 'p/m', calls: 20, failedCalls: 4);
    $said = $rules->of('a', ModelTier::Standard, [$old, $failing], ['standard' => ['p/m']]);

    expect($said)->toHaveCount(1)
        ->and($said[0]->type)->toBe(SuggestionType::FailsOften)
        ->and($said[0]->model)->toBe('p/m');
});

it('still counts an edited approval as such once the journal is erased of content', function (): void {
    $event = static fn (RunEventType $type, array $details): RunEvent => (new RunEvent('r', $type, new DateTimeImmutable, $details))->withoutContent();
    $reader = new class([$event(RunEventType::ModelCalled, ['provider' => 'p', 'model' => 'm']), $event(RunEventType::ApprovalRequested, ['approval' => 'a']), $event(RunEventType::ApprovalDecided, ['approval' => 'a', 'approved' => true, 'edited' => true, 'comment' => 'x'])]) implements RunFactReader
    {
        public function __construct(private readonly array $events) {}

        public function since(DateTimeImmutable $since, int $limit): array
        {
            return [new RunFacts('a', 0, $this->events)];
        }
    };

    $figures = (new ModelInsights($reader))->since(new DateTimeImmutable('-1 day'))['a'][0];

    expect([$figures->model, $figures->decisions, $figures->approved])->toBe(['p/m', 1, 0]);
});
