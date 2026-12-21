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
     */
    private function __construct(
        public MessageRole $role,
        public string $text = '',
        public array $toolCalls = [],
        public array $toolResults = [],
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
     * The results of the calls the model asked for in its last message.
     */
    public static function toolResults(ToolResult ...$results): self
    {
        return new self(MessageRole::Tool, toolResults: array_values($results));
    }
}
