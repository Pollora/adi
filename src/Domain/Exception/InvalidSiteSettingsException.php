<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Exception;

use InvalidArgumentException;

/**
 * Thrown when site settings cannot be read, kept or accepted.
 */
final class InvalidSiteSettingsException extends InvalidArgumentException
{
    public static function unreadable(): self
    {
        return new self('The site settings cannot be read.');
    }

    public static function unsaved(): self
    {
        return new self('The site settings cannot be kept.');
    }

    /**
     * What the code sets is not changed from the admin.
     */
    public static function setInCode(string $what): self
    {
        return new self(sprintf('The %s is set in code.', $what));
    }

    public static function unknown(string $kind, string $value): self
    {
        return new self(sprintf('"%s" is not a %s.', $value, $kind));
    }
}
