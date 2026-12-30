<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Exception;

use InvalidArgumentException;

/**
 * Thrown when budget settings cannot be read, kept or accepted.
 */
final class InvalidBudgetSettingsException extends InvalidArgumentException
{
    public static function unreadable(): self
    {
        return new self('The budget settings cannot be read.');
    }

    public static function unsaved(): self
    {
        return new self('The budget settings cannot be kept.');
    }

    /**
     * What the code sets is not changed from the admin.
     */
    public static function setInCode(string $what): self
    {
        return new self(sprintf('The %s is set in code.', $what));
    }

    public static function alertOutOfRange(): self
    {
        return new self('The alert threshold is a share from 1 to 100.');
    }

    public static function malformedModel(string $name): self
    {
        return new self(sprintf('"%s" is not a model: expected "provider/model".', $name));
    }
}
