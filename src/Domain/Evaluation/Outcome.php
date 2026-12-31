<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Evaluation;

/**
 * What an agent answered to one case.
 */
final readonly class Outcome
{
    /**
     * @param  list<array{ability: string, arguments: array<array-key, mixed>}>  $proposed  The writes it asked for, none made.
     */
    public function __construct(public string $answer, public array $proposed = []) {}
}
