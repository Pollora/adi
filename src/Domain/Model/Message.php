<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Model;

use Pollora\Adi\Domain\Tool\ToolCall;
use Pollora\Adi\Domain\Tool\ToolResult;

/**
 * One message of the conversation between adi and a model.
 */
final readonly class Message
{
    /**
     * @param  list<ToolCall>  $toolCalls
     * @param  list<ToolResult>  $toolResults
     * @param  array<array-key, mixed>|null  $providerState  What the answering model needs back unchanged.
     */
    private function __construct(
        public MessageRole $role,
        public string $text = '',
        public array $toolCalls = [],
        public array $toolResults = [],
        public ?array $providerState = null,
        public ?ModelRef $providerStateOf = null,
    ) {}

    /**
     * What the agent is asked, or the data it works on.
     */
    public static function user(string $text): self
    {
        return new self(MessageRole::User, $text);
    }

    /**
     * What the model answered, kept so that it can be sent back on the next call.
     */
    public static function model(string $text, ToolCall ...$calls): self
    {
        return new self(MessageRole::Model, $text, toolCalls: array_values($calls));
    }

    /**
     * Keep the answer of a model as its provider wrote it, such as signed reasoning
     * that the next call must send back. It only means something to that model.
     *
     * @param  array<array-key, mixed>  $state
     */
    public function withProviderState(ModelRef $model, array $state): self
    {
        return new self($this->role, $this->text, $this->toolCalls, $this->toolResults, $state, $model);
    }

    /**
     * The results of the calls the model asked for in its last message.
     */
    public static function toolResults(ToolResult ...$results): self
    {
        return new self(MessageRole::Tool, toolResults: array_values($results));
    }
}
