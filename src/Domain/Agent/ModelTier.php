<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Agent;

/**
 * How capable a model a task needs. The site maps each tier to real models.
 */
enum ModelTier: string
{
    case Small = 'small';
    case Standard = 'standard';
    case Expert = 'expert';

    /**
     * The next cheaper tier, or null when there is none.
     */
    public function lower(): ?self
    {
        return match ($this) {
            self::Expert => self::Standard,
            self::Standard => self::Small,
            self::Small => null,
        };
    }
}
