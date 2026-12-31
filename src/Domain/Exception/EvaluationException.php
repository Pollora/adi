<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Exception;

use RuntimeException;

/**
 * Thrown when reference cases are declared wrong or cannot be run.
 */
final class EvaluationException extends RuntimeException
{
    public static function emptyExpectation(string $kind): self
    {
        return new self(sprintf('The expectation "%s" says nothing to check.', $kind));
    }

    public static function badPattern(string $pattern): self
    {
        return new self(sprintf('"%s" is not a regular expression.', $pattern));
    }

    public static function emptyCase(string $name): self
    {
        return new self(sprintf('The case "%s" needs a name and at least one expectation.', $name));
    }

    public static function duplicateCase(string $name): self
    {
        return new self(sprintf('The case "%s" is declared twice.', $name));
    }

    public static function unknownDataset(string $agentId, string $dataset): self
    {
        return new self(sprintf('Agent "%s" has no dataset "%s".', $agentId, $dataset));
    }

    public static function noModel(string $agentId): self
    {
        return new self(sprintf('No configured model may do the task of agent "%s": name one.', $agentId));
    }

    public static function notQueued(string $agentId): self
    {
        return new self(sprintf('A case of agent "%s" could not be queued.', $agentId));
    }

    public static function readFailed(string $why): self
    {
        return new self('The reports could not be read: '.$why);
    }

    public static function writeFailed(string $why): self
    {
        return new self('The report could not be written: '.$why);
    }
}
