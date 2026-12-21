<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Exception;

use InvalidArgumentException;
use Pollora\Adi\Domain\Agent\TriggerType;

/**
 * Thrown when an agent is declared in a way adi cannot run safely.
 */
final class InvalidAgentDefinitionException extends InvalidArgumentException
{
    public static function malformedId(string $id): self
    {
        return new self(sprintf('Agent id "%s" is malformed: use lowercase words separated by dashes, such as "seo-writer".', $id));
    }

    public static function missingInstructions(string $id): self
    {
        return new self(sprintf('Agent "%s" has no instructions.', $id));
    }

    public static function malformedAbility(string $id, string $ability): self
    {
        return new self(sprintf('Agent "%s" uses "%s", which is not an ability name: expected "namespace/slug".', $id, $ability));
    }

    public static function approvalForUnusedAbility(string $id, string $ability): self
    {
        return new self(sprintf('Agent "%s" asks approval for "%s", which is not among the abilities it uses.', $id, $ability));
    }

    public static function unnamedTrigger(TriggerType $type): self
    {
        return new self(sprintf('A trigger of type "%s" needs a name.', $type->value));
    }

    public static function runBudgetAboveMonth(): self
    {
        return new self('The budget of one run cannot be higher than the budget of the month.');
    }

    public static function limitBelowOne(string $name, int $value): self
    {
        return new self(sprintf('The limit "%s" must be at least 1, %d given.', $name, $value));
    }

    public static function negativeLimit(string $name, int $value): self
    {
        return new self(sprintf('"%s" cannot be negative, %d given.', $name, $value));
    }
}
