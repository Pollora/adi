<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Run;

use DateTimeImmutable;

/**
 * Which runs someone looks for. A null part keeps every run.
 */
final readonly class RunFilter
{
    /**
     * @param  DateTimeImmutable|null  $from  Queued at this moment or later.
     * @param  DateTimeImmutable|null  $to  Queued at this moment or before.
     * @param  string|null  $objectType  Runs that recorded a change on an object of this type.
     * @param  string|null  $objectId  Narrows the type to one object.
     * @param  bool  $awaitingApply  Completed runs whose proposed changes wait to be applied.
     */
    public function __construct(
        public ?string $agentId = null,
        public ?RunStatus $status = null,
        public ?DateTimeImmutable $from = null,
        public ?DateTimeImmutable $to = null,
        public ?string $objectType = null,
        public ?string $objectId = null,
        public bool $awaitingApply = false,
    ) {}
}
