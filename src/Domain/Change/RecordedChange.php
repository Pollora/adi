<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Change;

use DateTimeImmutable;

/**
 * A change as a changeset keeps it.
 */
final readonly class RecordedChange
{
    /**
     * @param  int|null  $position  With $index, the call that made it: see ToolCall.
     * @param  int  $rank  Which of the changes of that call.
     * @param  array<array-key, mixed>  $arguments  What the ability was given; empty once erased.
     * @param  Change|null  $change  With the state read back after the call as $after, without content
     *                               once erased. Null for a write whose ability could not tell what it
     *                               would change: it cannot be undone.
     * @param  string|null  $beforeFingerprint  Null without a change, and once the content is erased.
     */
    public function __construct(
        public int $id,
        public string $runId,
        public string $callId,
        public ?int $position,
        public ?int $index,
        public int $rank,
        public string $ability,
        public array $arguments,
        public ?Change $change,
        public ?string $beforeFingerprint,
        public ChangeStatus $status,
        public DateTimeImmutable $createdAt,
    ) {}

    /**
     * Whether what was written can be put back.
     */
    public function reversible(): bool
    {
        return $this->change instanceof Change && $this->change->reversible;
    }
}
