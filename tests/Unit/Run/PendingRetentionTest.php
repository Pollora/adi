<?php

declare(strict_types=1);

use Pollora\Adi\Application\PurgeRuns;
use Pollora\Adi\Domain\Port\PendingContent;
use Pollora\Adi\Domain\Port\RunContent;
use Pollora\Adi\Domain\Run\Retention;

it('keeps what was proposed for its own duration, on a redacted site too', function (Retention $retention, string $expected): void {
    $content = new class implements PendingContent, RunContent
    {
        /** @var list<DateTimeImmutable> */
        public array $discarded = [];

        public function erase(DateTimeImmutable $endedBefore, int $limit): bool
        {
            return false;
        }

        public function discardPending(DateTimeImmutable $proposedBefore, int $limit): bool
        {
            $this->discarded[] = $proposedBefore;

            return false;
        }
    };

    (new PurgeRuns($content, $retention, fn () => new DateTimeImmutable('2026-12-29 10:00:00')))->purge();

    expect($content->discarded)->toEqual([new DateTimeImmutable($expected)]);
})->with([
    'by default' => [new Retention, '2026-12-22 10:00:00'],
    'redacted' => [new Retention(redacted: true), '2026-12-22 10:00:00'],
    'as configured' => [new Retention(pendingDays: 1), '2026-12-28 10:00:00'],
]);

it('refuses to let a proposal be applied forever or not at all', function (): void {
    expect(fn () => new Retention(pendingDays: 0))->toThrow(InvalidArgumentException::class);
});
