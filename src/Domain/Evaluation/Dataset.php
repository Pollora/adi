<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Evaluation;

use Pollora\Adi\Domain\Exception\EvaluationException;

/**
 * The reference cases of one agent, built by chaining.
 */
final class Dataset
{
    /** @var array<string, EvaluationCase> */
    private array $cases = [];

    public function __construct(public readonly string $agentId, public readonly string $name) {}

    /**
     * @param  array<array-key, mixed>  $inputs  Given to the agent. What it reads must exist on the site.
     * @param  list<Expectation>  $expect
     *
     * @throws EvaluationException When nothing is expected, or the name is taken.
     */
    public function case(string $name, array $inputs = [], array $expect = []): self
    {
        if (isset($this->cases[$name])) {
            throw EvaluationException::duplicateCase($name);
        }

        $this->cases[$name] = new EvaluationCase($name, $inputs, $expect);

        return $this;
    }

    /**
     * @return list<EvaluationCase>
     */
    public function cases(): array
    {
        return array_values($this->cases);
    }
}
