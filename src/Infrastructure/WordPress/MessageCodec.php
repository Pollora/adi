<?php

declare(strict_types=1);

namespace Pollora\Adi\Infrastructure\WordPress;

use Pollora\Adi\Domain\Model\Message;
use Pollora\Adi\Domain\Model\MessageRole;
use Pollora\Adi\Domain\Model\ModelRef;
use Pollora\Adi\Domain\Tool\ToolCall;
use Pollora\Adi\Domain\Tool\ToolResult;

/**
 * Writes a message as plain values, and reads it back.
 *
 * @internal
 */
final class MessageCodec
{
    /**
     * @return array<string, mixed>
     */
    public static function toArray(Message $message): array
    {
        return [
            'role' => $message->role->value,
            'text' => $message->text,
            'calls' => array_map(
                static fn (ToolCall $call): array => ['id' => $call->id, 'ability' => $call->ability, 'arguments' => $call->arguments, 'readable' => $call->readable],
                $message->toolCalls,
            ),
            'results' => array_map(
                static fn (ToolResult $result): array => ['id' => $result->callId, 'ability' => $result->ability, 'content' => $result->content, 'error' => $result->error],
                $message->toolResults,
            ),
            'state' => $message->providerState,
            'state_of' => $message->providerStateOf instanceof ModelRef
                ? ['provider' => $message->providerStateOf->provider, 'model' => $message->providerStateOf->model]
                : null,
        ];
    }

    /**
     * @param  array<array-key, mixed>  $values  As toArray() wrote them.
     */
    public static function fromArray(array $values): Message
    {
        $message = match (MessageRole::from((string) $values['role'])) {
            MessageRole::User => Message::user((string) $values['text']),
            MessageRole::Model => Message::model((string) $values['text'], ...array_map(
                static fn (array $call): ToolCall => new ToolCall((string) $call['id'], (string) $call['ability'], (array) $call['arguments'], (bool) $call['readable']),
                array_values((array) $values['calls']),
            )),
            MessageRole::Tool => Message::toolResults(...array_map(self::result(...), array_values((array) $values['results']))),
        };

        if (! is_array($values['state']) || ! is_array($values['state_of'])) {
            return $message;
        }

        return $message->withProviderState(
            new ModelRef((string) $values['state_of']['provider'], (string) $values['state_of']['model']),
            $values['state'],
        );
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private static function result(array $values): ToolResult
    {
        $call = new ToolCall((string) $values['id'], (string) $values['ability']);

        return $values['error'] === null
            ? ToolResult::success($call, $values['content'])
            : ToolResult::failure($call, (string) $values['error']);
    }
}
