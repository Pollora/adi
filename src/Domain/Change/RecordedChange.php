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
     * @param  array<array-key, mixed>  $arguments  What the ability was given; empty once erased.
     * @param  Change  $change  With the state read back after the call as $after. Once erased, without content.
     * @param  string  $beforeFingerprint  Kept after the content is erased.
     */
    public function __construct(
        public int $id,
        public string $runId,
        public string $callId,
        public string $ability,
        public array $arguments,
        public Change $change,
        public string $beforeFingerprint,
        public ChangeStatus $status,
        public DateTimeImmutable $createdAt,
    ) {}
}
