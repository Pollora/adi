<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use Pollora\Adi\Attributes\Checkpoint;
use Pollora\Adi\Attributes\Mission;
use Pollora\Adi\Attributes\Step;
use Pollora\Adi\Domain\Exception\InvalidMissionException;
use Pollora\Adi\Domain\Mission\StepKind;
use Pollora\Adi\Infrastructure\Missions\WpdbWorkflowPersistence;
use Pollora\Adi\MissionBuilder;
use Pollora\Adi\MissionRegistry;

#[Mission('weekly-news', label: 'Weekly news')]
final class WeeklyNewsMission
{
    #[Step('researcher')]
    public function research(): array
    {
        return ['topic' => 'news'];
    }

    /**
     * @param  array<string, mixed>  $results
     * @return array<string, mixed>
     */
    #[Step('writer', after: ['research'], label: 'Write it')]
    public function writeDraft(array $results): array
    {
        return ['notes' => $results['research']];
    }

    #[Checkpoint('Publish it?', after: ['write-draft'])]
    public function review(): void {}
}

it('reads a mission from the attributes of a class, in the order of its methods', function (): void {
    $registry = new MissionRegistry;
    $registry->addClass(WeeklyNewsMission::class);
    $mission = $registry->get('weekly-news');

    expect($mission?->label)->toBe('Weekly news')
        ->and(array_column($mission->steps, 'id'))->toBe(['research', 'write-draft', 'review'])
        ->and($mission->step('write-draft')?->label)->toBe('Write it')
        ->and($mission->step('write-draft')?->after)->toBe(['research'])
        ->and(($mission->step('write-draft')?->task)(['research' => 'found']))->toBe(['notes' => 'found'])
        ->and($mission->step('review')?->kind)->toBe(StepKind::Checkpoint)
        ->and($mission->step('review')?->question)->toBe('Publish it?')
        ->and($mission->step('unknown'))->toBeNull()
        ->and($registry->get('unknown'))->toBeNull();
});

it('refuses a mission declared wrong', function (Closure $declare): void {
    expect(fn () => $declare()->build())->toThrow(InvalidMissionException::class);
})->with([
    'a bad id' => [fn () => (new MissionBuilder('Bad Id'))->step('one', 'agent')],
    'no step' => [fn () => new MissionBuilder('empty')],
    'the same step twice' => [fn () => (new MissionBuilder('twice'))->step('one', 'agent')->step('one', 'agent')],
    'a step waiting for a later one' => [fn () => (new MissionBuilder('cycle'))->step('one', 'agent', ['two'])->step('two', 'agent')],
    'a step waiting for itself' => [fn () => (new MissionBuilder('self'))->step('one', 'agent', ['one'])],
    'no agent' => [fn () => (new MissionBuilder('nobody'))->step('one', '')],
]);

it('leaves a mission declared wrong aside, says why, and keeps the others', function (): void {
    $registry = new MissionRegistry;
    $registry->add((new MissionBuilder('weekly-news'))->step('one', 'agent'));
    $registry->add(new MissionBuilder('empty'));
    $registry->addClass(WeeklyNewsMission::class);
    $registry->addClass(stdClass::class);
    $log = ini_set('error_log', '/dev/null');

    try {
        expect(array_keys($registry->all()))->toBe(['weekly-news'])
            ->and($registry->get('weekly-news')?->steps)->toHaveCount(1)
            ->and($registry->problems())->toHaveCount(3);
    } finally {
        ini_set('error_log', (string) $log);
    }
});

it('creates a mission class through the factory it was given', function (): void {
    $made = [];
    $registry = new MissionRegistry(function (string $class) use (&$made): object {
        $made[] = $class;

        return new $class;
    });
    $registry->addClass(WeeklyNewsMission::class);
    $registry->all();

    expect($made)->toBe([WeeklyNewsMission::class]);
});

it('names the version of the engine it signs its records with', function (): void {
    expect(InstalledVersions::getPrettyVersion('neuron-core/neuron-ai'))->toBe(WpdbWorkflowPersistence::ENGINE);
});
