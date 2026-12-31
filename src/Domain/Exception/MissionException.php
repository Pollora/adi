<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Exception;

use RuntimeException;

/**
 * Thrown when a mission cannot be started, decided, cancelled or undone.
 */
final class MissionException extends RuntimeException
{
    public static function unknown(string $id): self
    {
        return new self(sprintf('There is no mission "%s".', $id));
    }

    public static function unknownRun(string $id): self
    {
        return new self(sprintf('There is no mission run "%s".', $id));
    }

    public static function notWaiting(string $step): self
    {
        return new self(sprintf('The step "%s" does not wait for a decision.', $step));
    }

    public static function notAllowed(): self
    {
        return new self('You may not decide this.');
    }

    public static function ownMission(): self
    {
        return new self('Whoever started a mission does not approve its checkpoints.');
    }

    public static function alreadyOver(): self
    {
        return new self('This mission is over.');
    }

    public static function notOver(): self
    {
        return new self('A mission is undone once it is over: cancel it first.');
    }

    public static function storage(string $why): self
    {
        return new self(sprintf('The mission could not be read or written: %s', $why));
    }
}
