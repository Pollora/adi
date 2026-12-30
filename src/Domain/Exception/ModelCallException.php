<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Exception;

use Pollora\Adi\Domain\Model\ModelRef;
use RuntimeException;
use Throwable;

/**
 * Thrown when a model call failed. Says whether trying again can help.
 */
final class ModelCallException extends RuntimeException
{
    /**
     * Built with temporary() or permanent(), so that the choice is always explicit.
     */
    private function __construct(
        string $message,
        public readonly bool $retryable,
        ?Throwable $previous,
        public readonly bool $cutShort = false,
    ) {
        parent::__construct($message, previous: $previous);
    }

    /**
     * Rate limit, timeout, provider down.
     */
    public static function temporary(ModelRef $model, string $detail, ?Throwable $previous = null): self
    {
        return new self(self::describe($model, $detail), true, $previous);
    }

    /**
     * Bad request, refused key, unknown model.
     */
    public static function permanent(ModelRef $model, string $detail, ?Throwable $previous = null): self
    {
        return new self(self::describe($model, $detail), false, $previous);
    }

    /**
     * The provider answered and stopped at a token limit, and nothing of the answer
     * can be read, its usage included: the call was paid for all the same.
     */
    public static function cutShort(ModelRef $model, string $detail): self
    {
        return new self(self::describe($model, $detail), false, null, true);
    }

    /**
     * The message shared by every kind of failure.
     */
    private static function describe(ModelRef $model, string $detail): string
    {
        return sprintf('Call to %s/%s failed: %s', $model->provider, $model->model, $detail);
    }
}
