<?php

declare(strict_types=1);

use PHPUnit\Framework\AssertionFailedError;
use Pollora\Adi\Adi;
use Pollora\Adi\AgentRegistry;
use Pollora\Adi\Domain\Run\RunStatus;
use Pollora\Adi\Domain\Tool\ToolEffect;
use Pollora\Adi\Testing\AdiFake;
use Pollora\Adi\Testing\FakeResponse;

/** A fake site where a post published in a category that does not exist yet cannot be foreseen. */
function publishingFake(bool &$category, FakeResponse ...$responses): AdiFake
{
    return Adi::fake(array_values($responses))
        ->ability('site/create-term', ToolEffect::Writes, static function () use (&$category): string {
            $category = true;

            return 'made';
        })
        ->ability('site/create-post', ToolEffect::Writes, publishes: static function (array $arguments) use (&$category): bool {
            return ($arguments['status'] ?? 'draft') === 'publish' && (! isset($arguments['category']) || $category);
        });
}

beforeEach(function (): void {
    Adi::useRegistry(new AgentRegistry);
    Adi::agent('publisher')->instructions('Publish.')->uses('site/create-term', 'site/create-post');
});

afterEach(function (): void {
    Adi::useRegistry(null);
});

it('lets a draft through, and asks before a call that publishes', function (): void {
    $category = false;
    $adi = publishingFake(
        $category,
        FakeResponse::toolCall('site/create-post', ['status' => 'draft']),
        FakeResponse::toolCall('site/create-post', ['status' => 'publish']),
        FakeResponse::text('Done.'),
    );

    $run = Adi::run('publisher');

    expect($run->status)->toBe(RunStatus::AwaitingApproval);
    Adi::assertAbilityCalled('site/create-post', fn (array $arguments): bool => $arguments === ['status' => 'draft']);
    expect(fn () => Adi::assertAbilityCalled('site/create-post', fn (array $arguments): bool => $arguments === ['status' => 'publish']))->toThrow(AssertionFailedError::class);
    Adi::assertRequestedApproval('publisher', 'site/create-post');

    expect($adi->approve($run)->status)->toBe(RunStatus::Completed);
    Adi::assertAbilityCalled('site/create-post', fn (array $arguments): bool => $arguments === ['status' => 'publish']);
});

it('does not publish when an earlier call of the same answer made it possible, and asks when made again', function (): void {
    $category = false;
    $publish = ['status' => 'publish', 'category' => 'news'];
    $adi = publishingFake(
        $category,
        FakeResponse::toolCall('site/create-term')->andToolCall('site/create-post', $publish),
        FakeResponse::toolCall('site/create-post', $publish),
        FakeResponse::text('Done.'),
    );

    $run = Adi::run('publisher');

    expect($run->status)->toBe(RunStatus::AwaitingApproval)
        ->and($adi->requests()[1]->messages[2]->toolResults[1]->error)->toContain('publishes');
    Adi::assertAbilityCalled('site/create-term');
    Adi::assertAbilityNotCalled('site/create-post');

    expect($adi->approve($run)->status)->toBe(RunStatus::Completed);
    Adi::assertAbilityCalled('site/create-post');
});
