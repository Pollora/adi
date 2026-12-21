<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Tool;

/**
 * What a tool call gave back. A failure is a result too: the model reads it and adapts.
 */
final readonly class ToolResult
{
    private function __construct(
        public string $callId,
        public string $ability,
        public mixed $content,
        public ?string $error,
    ) {}

    public static function success(ToolCall $call, mixed $content): self
    {
        return new self($call->id, $call->ability, $content, null);
    }

    public static function failure(ToolCall $call, string $error): self
    {
        return new self($call->id, $call->ability, null, $error);
    }

    public function failed(): bool
    {
        return $this->error !== null;
    }
}
