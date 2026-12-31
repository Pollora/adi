<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Port;

use Pollora\Adi\Domain\Evaluation\EvaluationReport;
use Pollora\Adi\Domain\Exception\EvaluationException;

/**
 * Keeps the reports of evaluations.
 */
interface EvaluationStore
{
    /**
     * @throws EvaluationException
     */
    public function save(EvaluationReport $report): void;

    /**
     * The last report of each agent, dataset and model.
     *
     * @return list<EvaluationReport>
     *
     * @throws EvaluationException
     */
    public function latest(): array;
}
