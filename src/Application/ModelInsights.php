<?php

declare(strict_types=1);

namespace Pollora\Adi\Application;

use DateTimeImmutable;
use Pollora\Adi\Domain\Insights\ModelFigures;
use Pollora\Adi\Domain\Insights\RunFacts;
use Pollora\Adi\Domain\Port\RunFactReader;
use Pollora\Adi\Domain\Run\RunEventType;
use Pollora\Adi\Domain\Run\RunStatus;

/**
 * Counts, by agent and model, what the journal says happened.
 */
final readonly class ModelInsights
{
    public function __construct(private RunFactReader $runs) {}

    /**
     * @param  int  $limit  Runs read at most, the newest.
     * @return array<string, list<ModelFigures>> By agent.
     */
    public function since(DateTimeImmutable $since, int $limit = 2000): array
    {
        /** @var array<string, array<string, ModelFigures>> $figures */
        $figures = [];

        foreach ($this->runs->since($since, $limit) as $run) {
            $this->count($run, $figures);
        }

        return array_map(array_values(...), $figures);
    }

    /**
     * @param  array<string, array<string, ModelFigures>>  $figures
     */
    private function count(RunFacts $run, array &$figures): void
    {
        $answering = null;
        $startedAt = null;
        $seconds = 0;

        /** @var array<string, string> $asked The model behind each approval asked. */
        $asked = [];

        foreach ($run->events as $event) {
            $details = $event->details;

            if ($event->type === RunEventType::StatusChanged) {
                $at = $event->at->getTimestamp();
                $seconds += $startedAt === null ? 0 : $at - $startedAt;
                $startedAt = ($details['status'] ?? null) === RunStatus::Running->value ? $at : null;

                continue;
            }

            if ($event->type === RunEventType::ModelCalled && is_string($details['provider'] ?? null) && is_string($details['model'] ?? null)) {
                $model = $details['provider'].'/'.$details['model'];
                // `failed` is what is left of an error once its content is erased.
                $failed = isset($details['error']) || isset($details['failed']);
                $this->add($figures, $run->agentId, $model, calls: 1, failedCalls: (int) $failed);
                $answering = $failed ? $answering : $model;
            } elseif ($event->type === RunEventType::ApprovalRequested && $answering !== null && is_string($details['approval'] ?? null)) {
                $asked[$details['approval']] = $answering;
            } elseif ($event->type === RunEventType::ApprovalDecided && isset($asked[$details['approval'] ?? ''])) {
                $asItWas = ($details['approved'] ?? false) === true && ! isset($details['edited']);
                $this->add($figures, $run->agentId, $asked[$details['approval']], decisions: 1, approved: (int) $asItWas);
            }
        }

        if ($answering !== null) {
            $this->add($figures, $run->agentId, $answering, runs: 1, cost: $run->cost, seconds: $seconds);
        }
    }

    /**
     * @param  array<string, array<string, ModelFigures>>  $figures
     */
    private function add(array &$figures, string $agentId, string $model, int $runs = 0, int $calls = 0, int $failedCalls = 0, int $decisions = 0, int $approved = 0, int $cost = 0, int $seconds = 0): void
    {
        $figures[$agentId][$model] = ($figures[$agentId][$model] ?? new ModelFigures($agentId, $model))
            ->plus($runs, $calls, $failedCalls, $decisions, $approved, $cost, $seconds);
    }
}
