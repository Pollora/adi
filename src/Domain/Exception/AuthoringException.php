<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Exception;

use RuntimeException;

/**
 * Thrown when an agent cannot be created or changed from the admin.
 */
final class AuthoringException extends RuntimeException
{
    public static function locked(): self
    {
        return new self('Agents cannot be created or changed from the admin of this site.');
    }

    public static function notOffered(string $ability): self
    {
        return new self(sprintf('The ability "%s" is not offered to agents created in the admin.', $ability));
    }

    /**
     * @param  list<string>  $capabilities
     */
    public static function beyondYourRights(array $capabilities): self
    {
        return new self(sprintf('This agent would hold rights you do not have: %s.', implode(', ', $capabilities)));
    }

    public static function unknownAgent(string $id): self
    {
        return new self(sprintf('No agent "%s" was created in the admin.', $id));
    }
}
