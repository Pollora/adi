<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Tool;

/**
 * What a tool does to the site, as its ability declares it.
 */
enum ToolEffect: string
{
    case Reads = 'reads';
    case Writes = 'writes';
    case Destructive = 'destructive';

    /** The ability declares nothing, so the worst is assumed. */
    case Unknown = 'unknown';

    /**
     * Read the annotations of a WordPress ability, each of which may be missing.
     */
    public static function fromAnnotations(?bool $readonly, ?bool $destructive): self
    {
        return match (true) {
            $destructive === true => self::Destructive,
            $readonly === true => self::Reads,
            $readonly === false && $destructive === false => self::Writes,
            default => self::Unknown,
        };
    }
}
