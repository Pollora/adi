<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Insights;

use Pollora\Adi\Domain\Agent\ModelTier;

/**
 * Fixed rules, each asking for enough cases before saying anything.
 */
final readonly class SuggestionRules
{
    /** Decisions, or calls, under which nothing is said. */
    public const int ENOUGH = 20;

    private const int NEARLY_ALWAYS = 95;

    private const int OFTEN_REFUSED = 70;

    private const int FAILS_OFTEN = 20;

    /**
     * @param  list<ModelFigures>  $figures  Those of one agent.
     * @param  array<string, list<string>>  $tiers  The models of each tier now, by its name.
     * @return list<Suggestion>
     */
    public function of(string $agentId, ModelTier $tier, array $figures, array $tiers): array
    {
        $current = $tiers[$tier->value] ?? [];
        $decisions = 0;
        $approved = 0;
        $suggestions = [];

        foreach ($figures as $one) {
            // A model no longer in the tier says nothing of what the agent uses now.
            if (! in_array($one->model, $current, true)) {
                continue;
            }

            $decisions += $one->decisions;
            $approved += $one->approved;

            if ($one->calls >= self::ENOUGH && $one->failedCalls * 100 >= $one->calls * self::FAILS_OFTEN) {
                $suggestions[] = new Suggestion(SuggestionType::FailsOften, $agentId, $tier, $one->calls, $one->failedCalls, model: $one->model);
            }
        }

        if ($decisions < self::ENOUGH) {
            return $suggestions;
        }

        if ($approved * 100 >= $decisions * self::NEARLY_ALWAYS) {
            $smaller = $this->configured($tier->lower(), $tiers);
            $suggestions[] = new Suggestion($smaller instanceof ModelTier ? SuggestionType::TrySmallerTier : SuggestionType::HoldsUp, $agentId, $tier, $decisions, $approved, $smaller);
        } elseif ($approved * 100 < $decisions * self::OFTEN_REFUSED) {
            $larger = $this->configured($this->larger($tier), $tiers);

            if ($larger instanceof ModelTier) {
                $suggestions[] = new Suggestion(SuggestionType::TryLargerTier, $agentId, $tier, $decisions, $approved, $larger);
            }
        }

        return $suggestions;
    }

    /**
     * @param  array<string, list<string>>  $tiers
     */
    private function configured(?ModelTier $tier, array $tiers): ?ModelTier
    {
        return $tier instanceof ModelTier && ($tiers[$tier->value] ?? []) !== [] ? $tier : null;
    }

    private function larger(ModelTier $tier): ?ModelTier
    {
        return match ($tier) {
            ModelTier::Small => ModelTier::Standard,
            ModelTier::Standard => ModelTier::Expert,
            ModelTier::Expert => null,
        };
    }
}
