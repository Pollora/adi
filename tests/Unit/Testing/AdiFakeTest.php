<?php

declare(strict_types=1);

use PHPUnit\Framework\AssertionFailedError;
use Pollora\Adi\Adi;
use Pollora\Adi\AgentRegistry;
use Pollora\Adi\Domain\Model\ModelPrice;
use Pollora\Adi\Domain\Money;
use Pollora\Adi\Domain\Run\RunStatus;
use Pollora\Adi\Domain\Tool\ToolEffect;
use Pollora\Adi\Testing\AdiFake;
use Pollora\Adi\Testing\FakeResponse;
use Pollora\Adi\Testing\FakeUsageException;
use Pollora\Adi\Tests\Fixtures\Testing\TitleWriter;

/** A fake site with the three abilities of the cleaner. */
function cleanerFake(FakeResponse ...$responses): AdiFake
{
    return Adi::fake(array_values($responses))
        ->ability('site/read-post', ToolEffect::Reads, ['title' => 'Old'])
        ->ability('site/update-post', ToolEffect::Writes)
        ->ability('site/delete-draft', ToolEffect::Destructive);
}

beforeEach(function (): void {
    Adi::useRegistry(new AgentRegistry);
    Adi::agent('cleaner')->instructions('Clean.')->uses('site/read-post', 'site/delete-draft', 'site/update-post');
});

afterEach(function (): void {
    Adi::useRegistry(null);
});

/** What the README shows. */
it('writes a title, and asks before deleting the draft it replaces', function (): void {
    $adi = Adi::fake([
        FakeResponse::toolCall('site/read-post', ['id' => 42]),
        FakeResponse::toolCall('site/delete-draft', ['id' => 41]),
        FakeResponse::json(['title' => 'A better title']),
    ])
        ->ability('site/read-post', ToolEffect::Reads, ['title' => 'Old title'])
        ->ability('site/delete-draft', ToolEffect::Destructive);

    $run = Adi::run(TitleWriter::class, ['post' => 42]);

    expect($run->status)->toBe(RunStatus::AwaitingApproval);
    Adi::assertAbilityCalled('site/read-post', fn (array $arguments): bool => $arguments === ['id' => 42]);
    Adi::assertRequestedApproval(TitleWriter::class, 'site/delete-draft');
    Adi::assertNothingWritten();

    expect($adi->approve($run)->status)->toBe(RunStatus::Completed);
    Adi::assertAbilityCalled('site/delete-draft');
    Adi::assertBudgetReserved(lessThan: 0.10);
});

it('gives the model what the ability answered', function (): void {
    $adi = cleanerFake(FakeResponse::toolCall('site/read-post'), FakeResponse::text('Done.'))
        ->ability('site/read-post', ToolEffect::Reads, static fn (array $arguments): array => ['asked' => $arguments]);

    expect(Adi::run('cleaner')->status)->toBe(RunStatus::Completed)
        ->and($adi->requests())->toHaveCount(2)
        ->and($adi->requests()[1]->messages[2]->toolResults[0]->content)->toBe(['asked' => []]);
});

it('cancels a run whose call is refused, with nothing written', function (): void {
    $adi = cleanerFake(FakeResponse::toolCall('site/delete-draft')->andToolCall('site/update-post'));
    $run = Adi::run('cleaner');

    expect($adi->refuse($run)->status)->toBe(RunStatus::Cancelled);
    Adi::assertNothingWritten();
    Adi::assertAbilityNotCalled('site/update-post');
});

it('takes an ability of unknown effect for one that writes', function (): void {
    $adi = cleanerFake(FakeResponse::toolCall('site/read-post'), FakeResponse::text('Done.'))
        ->ability('site/read-post', ToolEffect::Unknown);
    $run = Adi::run('cleaner');

    expect($run->status)->toBe(RunStatus::AwaitingApproval);
    $adi->approve($run);

    expect(fn () => Adi::assertNothingWritten())->toThrow(AssertionFailedError::class, 'site/read-post');
});

it('writes nothing on a dry run', function (): void {
    Adi::agent('rehearsal')->instructions('Try.')->uses('site/update-post')->dryRun();
    cleanerFake(FakeResponse::toolCall('site/update-post'), FakeResponse::text('Done.'));

    expect(Adi::run('rehearsal')->status)->toBe(RunStatus::Completed);
    Adi::assertNothingWritten();
    Adi::assertAbilityNotCalled('site/update-post');
});

it('stops a run at the budget of its agent', function (): void {
    Adi::agent('poor')->instructions('Write.')->budget(perRun: 0.000001);
    $adi = Adi::fake([FakeResponse::text('Never asked.')]);

    expect(Adi::run('poor')->status)->toBe(RunStatus::BudgetExceeded)
        ->and($adi->requests())->toBe([])
        ->and(fn () => Adi::assertBudgetReserved(lessThan: 1))->toThrow(AssertionFailedError::class, 'No budget');
});

it('takes the price it is given', function (): void {
    Adi::agent('writer')->instructions('Write.');
    Adi::fake([FakeResponse::text('Done.')], new ModelPrice(Money::of(1000), Money::of(1000)));

    // 1000 tokens in and 100 out.
    expect(Adi::run('writer')->cost->micros)->toBe(1_100_000);
});

it('ends a run when the provider fails', function (): void {
    cleanerFake(FakeResponse::failure('the provider is down'));

    $run = Adi::run('cleaner');

    expect($run->status)->toBe(RunStatus::Failed)
        ->and($run->reason)->toContain('the provider is down');
});

it('says so when the test did not give the run what it needs', function (Closure $run, string $said): void {
    expect($run)->toThrow(FakeUsageException::class, $said);
})->with([
    'no response left' => [function (): void {
        cleanerFake();
        Adi::run('cleaner');
    }, 'no response left'],
    'an ability not declared' => [function (): void {
        Adi::fake([FakeResponse::text('Done.')]);
        Adi::run('cleaner');
    }, 'site/read-post'],
    'a result that throws' => [function (): void {
        cleanerFake(FakeResponse::toolCall('site/read-post'))
            ->ability('site/read-post', ToolEffect::Reads, static fn () => throw new RuntimeException('broken'));
        Adi::run('cleaner');
    }, 'broken'],
    'a class that is no agent' => [function (): void {
        cleanerFake();
        Adi::run(stdClass::class);
    }, 'neither'],
    'nothing to approve' => [function (): void {
        $adi = cleanerFake(FakeResponse::text('Done.'));
        $adi->approve(Adi::run('cleaner'));
    }, 'no decision'],
]);

it('runs the same work as often as it is asked, and forgets it at the next fake', function (): void {
    cleanerFake(FakeResponse::toolCall('site/read-post'), FakeResponse::text('Done.'), FakeResponse::text('Again.'));
    Adi::run('cleaner', ['post' => 1]);

    expect(Adi::run('cleaner', ['post' => 1])->status)->toBe(RunStatus::Completed);

    cleanerFake();
    expect(fn () => Adi::assertAbilityCalled('site/read-post'))->toThrow(AssertionFailedError::class, 'not called');
});

it('fails each assertion that does not hold', function (Closure $assertion): void {
    cleanerFake(FakeResponse::toolCall('site/read-post', ['id' => 1]), FakeResponse::text('Done.'));
    Adi::run('cleaner');

    expect($assertion)->toThrow(AssertionFailedError::class);
})->with([
    'ability not called' => [fn () => Adi::assertAbilityCalled('site/update-post')],
    'other arguments' => [fn () => Adi::assertAbilityCalled('site/read-post', static fn (array $arguments): bool => $arguments === ['id' => 2])],
    'ability called' => [fn () => Adi::assertAbilityNotCalled('site/read-post')],
    'no approval' => [fn () => Adi::assertRequestedApproval('cleaner')],
    'budget too high' => [fn () => Adi::assertBudgetReserved(lessThan: 0.000001)],
]);

it('takes a declared id for an agent, even when PHP has a class of that name', function (): void {
    Adi::agent('generator')->instructions('Write.');
    Adi::fake([FakeResponse::text('Done.')]);

    expect(Adi::run('generator')->status)->toBe(RunStatus::Completed)
        ->and(fn () => Adi::assertRequestedApproval('generator'))->toThrow(AssertionFailedError::class);
});

it('counts a call that cost more than was set aside for it', function (): void {
    Adi::agent('brief')->instructions('Hi.');
    Adi::fake([FakeResponse::text('Done.')], new ModelPrice(Money::of(1000), Money::zero()));
    Adi::run('brief');

    expect(fn () => Adi::assertBudgetReserved(lessThan: 0.5))->toThrow(AssertionFailedError::class, 'committed');
});

it('runs nothing outside a fake', function (): void {
    Adi::useRegistry(new AgentRegistry);

    expect(fn () => Adi::run('cleaner'))->toThrow(FakeUsageException::class, 'Adi::fake()');
});
