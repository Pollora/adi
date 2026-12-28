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
     * @param  bool  $refused  Whether the provider stopped the answer, such as for its content. The call is billed all the same.
     * @param  array<array-key, mixed>|null  $providerState  See Message::withProviderState().
     */
    public function __construct(
        public ModelRef $model,
        public string $text,
        public TokenUsage $usage,
        public array $toolCalls = [],
        public bool $truncated = false,
        public bool $refused = false,
        public ?array $providerState = null,
    ) {}

    /**
     * The answer as a message of the conversation, to send back on the next call.
     */
    public function toMessage(): Message
    {
        $message = Message::model($this->text, ...$this->toolCalls);

        return $this->providerState === null ? $message : $message->withProviderState($this->model, $this->providerState);
    }

    /**
     * Whether the model waits for tool results before it can go on.
     */
    public function wantsTools(): bool
    {
        return $this->toolCalls !== [];
    }
}
