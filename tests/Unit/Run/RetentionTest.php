<?php

declare(strict_types=1);

use Pollora\Adi\Application\PurgeRuns;
use Pollora\Adi\Application\RedactedRunJournal;
use Pollora\Adi\Domain\Port\RunContent;
use Pollora\Adi\Domain\Run\Retention;
use Pollora\Adi\Domain\Run\RunEvent;
use Pollora\Adi\Domain\Run\RunEventType;
use Pollora\Adi\Testing\InMemoryRunJournal;

/** Content that always has more to erase, unless told how many passes it takes. */
function contentToErase(int $passes = PHP_INT_MAX): RunContent
{
    return new class($passes) implements RunContent
    {
        /** @var list<DateTimeImmutable> */
        public array $asked = [];

        public function __construct(private readonly int $passes) {}

        public function erase(DateTimeImmutable $endedBefore, int $limit): bool
        {
            $this->asked[] = $endedBefore;

            return count($this->asked) < $this->passes;
        }
    };
}

it('erases what ended 30 days ago, or at once when redacted', function (Retention $retention, string $expected): void {
    $content = contentToErase(1);

    (new PurgeRuns($content, $retention, fn () => new DateTimeImmutable('2026-12-29 10:00:00')))->purge();

    expect($content->asked)->toEqual([new DateTimeImmutable($expected)]);
})->with([
    'by default' => [new Retention, '2026-11-29 10:00:00'],
    'as configured' => [new Retention(days: 1), '2026-12-28 10:00:00'],
    'redacted' => [new Retention(days: 30, redacted: true), '2026-12-29 10:00:00'],
]);

it('goes on while some is left, but never holds a worker', function (): void {
    $short = contentToErase(3);
    $endless = contentToErase();

    (new PurgeRuns($short))->purge();
    (new PurgeRuns($endless))->purge();

    expect($short->asked)->toHaveCount(3)->and($endless->asked)->toHaveCount(10);
});

it('refuses a negative retention', function (): void {
    new Retention(days: -1);
})->throws(InvalidArgumentException::class);

it('keeps what happened and drops what was handled', function (): void {
    $event = new RunEvent('run-1', RunEventType::ToolCalled, new DateTimeImmutable, [
        'position' => 1, 'index' => 0, 'ability' => 'site/read', 'content' => ['email' => 'a@example.com'],
        'error' => 'No post for a@example.com', 'arguments' => ['email' => 'a@example.com'], 'added_later' => 'unknown',
    ]);
    $kept = ['position' => 1, 'index' => 0, 'ability' => 'site/read', 'failed' => true];

    expect($event->withoutContent()->details)->toBe($kept)
        ->and($event->withoutContent()->withoutContent()->details)->toBe($kept);
});

it('gives the journal no content only when redacted', function (bool $redacted, array $expected): void {
    $journal = new InMemoryRunJournal;

    (new RedactedRunJournal($journal, new Retention(redacted: $redacted)))
        ->record(new RunEvent('run-1', RunEventType::ToolStarted, new DateTimeImmutable, ['ability' => 'site/read', 'arguments' => ['id' => 1]]));

    expect($journal->of('run-1')[0]->details)->toBe($expected);
})->with([
    'redacted' => [true, ['ability' => 'site/read']],
    'kept' => [false, ['ability' => 'site/read', 'arguments' => ['id' => 1]]],
]);

it('keeps changesets longer than the rest, except when redacted', function (Retention $retention, string $expected): void {
    expect($retention->changesetCutoff(new DateTimeImmutable('2026-12-29 10:00:00')))->toEqual(new DateTimeImmutable($expected));
})->with([
    'by default' => [new Retention, '2026-09-30 10:00:00'],
    'as configured' => [new Retention(changesetDays: 10), '2026-12-19 10:00:00'],
    'redacted' => [new Retention(redacted: true), '2026-12-29 10:00:00'],
]);
