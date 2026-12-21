<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Tool;

/**
 * What a tool call gave back. A failure is a result too: the model reads it and adapts.
 */
final readonly class ToolResult
{
    /**
     * Built with success() or failure(), so that content and error never come together.
     */
    private function __construct(
        public string $callId,
        public string $ability,
        public mixed $content,
        public ?string $error,
    ) {}

    /**
     * The tool ran and gave this content, which must be serialisable as JSON.
     */
    public static function success(ToolCall $call, mixed $content): self
    {
        return new self($call->id, $call->ability, $content, null);
    }

    /**
     * The tool did not run or did not finish. The model reads the reason, so keep secrets out of it.
     */
    public static function failure(ToolCall $call, string $error): self
    {
        return new self($call->id, $call->ability, null, $error);
    }

    /**
     * Whether the content is missing because the call failed.
     */
    public function failed(): bool
    {
        return $this->error !== null;
    }
}
