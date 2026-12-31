<?php

declare(strict_types=1);

namespace Pollora\Adi;

use Pollora\Adi\Domain\Evaluation\Dataset;

/**
 * The datasets declared by code.
 */
final class EvaluationRegistry
{
    /** @var array<string, Dataset> */
    private array $datasets = [];

    /**
     * The dataset of this agent and name, created the first time it is asked for.
     */
    public function dataset(string $agentId, string $name = 'default'): Dataset
    {
        return $this->datasets[$agentId.'/'.$name] ??= new Dataset($agentId, $name);
    }

    public function find(string $agentId, string $name = 'default'): ?Dataset
    {
        return $this->datasets[$agentId.'/'.$name] ?? null;
    }

    /**
     * @return list<Dataset>
     */
    public function all(): array
    {
        return array_values($this->datasets);
    }
}
