<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Insights;

/**
 * What the figures of an agent suggest.
 */
enum SuggestionType: string
{
    /** Its tier is nearly always approved: a cheaper one may do. */
    case TrySmallerTier = 'try_smaller_tier';
    /** The smallest tier in use is nearly always approved. */
    case HoldsUp = 'holds_up';
    /** Its changes are often refused or edited: a stronger tier may do better. */
    case TryLargerTier = 'try_larger_tier';
    /** Calls to one of its models often fail. */
    case FailsOften = 'fails_often';
}
