<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Exception;

use DomainException;

/**
 * Thrown when an agent uses an ability that is not registered on the site.
 */
final class UnknownAbilityException extends DomainException
{
    /**
     * Names every missing ability at once, to be fixed in one go.
     *
     * @param  non-empty-list<string>  $abilities  The missing ones.
     */
    public static function usedBy(string $agentId, array $abilities): self
    {
        return new self(sprintf('Agent "%s" uses abilities that are not registered: %s.', $agentId, implode(', ', $abilities)));
    }
}
