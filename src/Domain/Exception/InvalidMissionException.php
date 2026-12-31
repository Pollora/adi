<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Exception;

use InvalidArgumentException;

/**
 * Thrown when a mission is declared wrong.
 */
final class InvalidMissionException extends InvalidArgumentException
{
    public static function badId(string $id): self
    {
        return new self(sprintf('A mission id is made of lowercase words separated by dashes, 64 characters at most: "%s" is not.', $id));
    }

    public static function noSteps(string $id): self
    {
        return new self(sprintf('Mission "%s" has no step.', $id));
    }

    public static function badStep(string $id, string $step): self
    {
        return new self(sprintf('Mission "%s" declares the step "%s" wrong: its id is taken or badly written, or it names no agent.', $id, $step));
    }

    public static function unknownDependency(string $id, string $step): self
    {
        return new self(sprintf('Step "%2$s" of mission "%1$s" waits for a step that is not declared before it.', $id, $step));
    }

    public static function duplicate(string $id): self
    {
        return new self(sprintf('Mission "%s" is declared twice.', $id));
    }

    public static function notDeclared(string $class): self
    {
        return new self(sprintf('%s is not a mission: it needs #[Mission] and methods marked #[Step] or #[Checkpoint].', $class));
    }
}
