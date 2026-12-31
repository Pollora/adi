<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Evaluation;

use Pollora\Adi\Domain\Exception\EvaluationException;

/**
 * One reference case: what the agent is given, and what a good answer does.
 */
final readonly class EvaluationCase
{
    /** @var non-empty-list<Expectation> */
    public array $expectations;

    /**
     * @param  array<array-key, mixed>  $inputs
     * @param  list<Expectation>  $expect
     *
     * @throws EvaluationException When nothing is expected.
     */
    public function __construct(public string $name, public array $inputs, array $expect)
    {
        if (trim($name) === '' || $expect === []) {
            throw EvaluationException::emptyCase($name);
        }

        $this->expectations = $expect;
    }
}
