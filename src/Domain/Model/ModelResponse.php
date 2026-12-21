<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Model;

use Pollora\Adi\Domain\Tool\ToolCall;

/**
 * What a model answered: text, tool calls, or both.
 */
final readonly class ModelResponse
{
    /**
     * @param  ModelRef  $model  The model that really answered.
     * @param  list<ToolCall>  $toolCalls
     * @param  bool  $truncated  Whether the answer hit the output limit and is incomplete.
     */
    public function __construct(
        public ModelRef $model,
        public string $text,
        public TokenUsage $usage,
        public array $toolCalls = [],
        public bool $truncated = false,
    ) {}

    /**
     * Whether the model waits for tool results before it can go on.
     */
    public function wantsTools(): bool
    {
        return $this->toolCalls !== [];
    }
}
