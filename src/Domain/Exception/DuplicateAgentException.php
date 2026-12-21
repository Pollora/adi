<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Exception;

use LogicException;

/**
 * Thrown when two agents have the same id.
 */
final class DuplicateAgentException extends LogicException
{
    /**
     * Neither wins: a run would otherwise depend on the order files are loaded in.
     *
     * @param  string  $first  Where the id was first declared.
     * @param  string  $second  Where it was declared again.
     */
    public static function for(string $id, string $first, string $second): self
    {
        return new self(sprintf('Agent id "%s" is declared twice: by %s and by %s.', $id, $first, $second));
    }
}
