<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Mission;

use Closure;

/**
 * One step of a mission, as declared.
 */
final readonly class MissionStep
{
    /**
     * @param  list<string>  $after  Ids of the steps that must be done first.
     * @param  (Closure(array<string, mixed>): array<array-key, mixed>)|null  $task  Given the results of the
     *                                                                               steps before, by id, returns
     *                                                                               what the agent works on. Throws
     *                                                                               InvalidStepResultException to stop.
     */
    public function __construct(
        public string $id,
        public StepKind $kind,
        public string $label,
        public string $agent = '',
        public array $after = [],
        public ?Closure $task = null,
        public string $question = '',
    ) {}
}
