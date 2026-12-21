<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Run;

use DateTimeImmutable;

/**
 * A fact about a run, for the journal and for whoever listens.
 */
final readonly class RunEvent
{
    /**
     * @param  array<string, mixed>  $details
     */
    public function __construct(
        public string $runId,
        public RunEventType $type,
        public DateTimeImmutable $at,
        public array $details = [],
    ) {}
}
