<?php

declare(strict_types=1);

namespace Pollora\Adi\Testing;

use LogicException;
use Throwable;

/**
 * A test that did not give its fake what a run needed.
 */
final class FakeUsageException extends LogicException
{
    public static function noResponseLeft(): self
    {
        return new self('The fake model has no response left: give Adi::fake() one for each call the run makes.');
    }

    public static function undeclaredAbility(string $ability): self
    {
        return new self(sprintf('Ability "%s" is not registered: declare what it does with ->ability(\'%s\', ToolEffect::Reads).', $ability, $ability));
    }

    public static function resultFailed(string $ability, Throwable $error): self
    {
        return new self(sprintf('The result given for ability "%s" threw: %s', $ability, $error->getMessage()), previous: $error);
    }

    public static function notFaking(): self
    {
        return new self('Call Adi::fake() first. Outside tests, a run is started with StartRun.');
    }

    public static function unknownAgentClass(string $agent): self
    {
        return new self(sprintf('"%s" is neither a declared agent nor a class that extends BaseAgent with #[Agent].', $agent));
    }

    public static function nothingPending(string $runId): self
    {
        return new self(sprintf('Run "%s" waits for no decision.', $runId));
    }

    public static function duplicateRun(string $agentId): self
    {
        return new self(sprintf('The run of agent "%s" was taken for one already made.', $agentId));
    }
}
