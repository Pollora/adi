<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Insights;

use Pollora\Adi\Domain\Agent\ModelTier;

/**
 * Something a person may change, with the figures that say so. It changes nothing.
 */
final readonly class Suggestion
{
    /**
     * @param  ModelTier  $tier  The tier of the agent now.
     * @param  int  $count  What the share is of: decisions, or calls for a model that fails.
     * @param  int  $of  Of those, the ones approved, or the calls that failed.
     * @param  ModelTier|null  $to  The tier to try instead.
     * @param  string|null  $model  The model that fails.
     */
    public function __construct(
        public SuggestionType $type,
        public string $agentId,
        public ModelTier $tier,
        public int $count,
        public int $of,
        public ?ModelTier $to = null,
        public ?string $model = null,
    ) {}
}
