<?php

declare(strict_types=1);

use Pollora\Adi\Domain\Exception\ModelCallException;
use Pollora\Adi\Domain\Model\Message;
use Pollora\Adi\Domain\Model\ModelRef;
use Pollora\Adi\Domain\Model\ModelRequest;
use Pollora\Adi\Domain\Tool\ToolDefinition;
use Pollora\Adi\Domain\Tool\ToolResult;
use Pollora\Adi\Infrastructure\WordPress\AiClientModelGateway;
use WordPress\AiClient\Providers\ProviderRegistry;

require_once __DIR__.'/FakeProvider.php';

/** @param  list<Message>  $messages */
function fakeRequest(array $messages): ModelRequest
{
    $tool = new ToolDefinition('site/read', 'Read a post.', ['type' => 'object', 'properties' => ['id' => ['type' => 'integer']]]);

    return new ModelRequest(new ModelRef(FakeProvider::ID, 'fake-1'), 'You read posts.', $messages, 200, 45, [$tool]);
}

/**
 * @param  array<string, mixed>  $message
 * @return array<string, mixed>
 */
function fakeCompletion(array $message, string $reason): array
{
    return [
        'id' => 'completion-1',
        'choices' => [['index' => 0, 'message' => ['role' => 'assistant'] + $message, 'finish_reason' => $reason]],
        'usage' => ['prompt_tokens' => 30, 'completion_tokens' => 12, 'total_tokens' => 42],
    ];
}

beforeEach(function (): void {
    $this->answers = [];
    $this->sent = [];
    $this->intercept = function (mixed $preempt, array $arguments, string $url): mixed {
        if (! str_starts_with($url, FakeProvider::URL)) {
            return $preempt;
        }

        [$code, $body] = str_ends_with($url, '/models') ? [200, ['data' => [['id' => 'fake-1']]]] : array_shift($this->answers);

        if (! str_ends_with($url, '/models')) {
            $this->sent[] = ['timeout' => $arguments['timeout'], 'body' => json_decode((string) $arguments['body'], true)];
        }

        return ['headers' => [], 'body' => (string) wp_json_encode($body), 'response' => ['code' => $code, 'message' => ''], 'cookies' => [], 'filename' => null];
    };
    add_filter('pre_http_request', $this->intercept, 10, 3);
    FakeProvider::install();
});

afterEach(function (): void {
    remove_filter('pre_http_request', $this->intercept);
});

it('carries a tool call and its results through the client of core', function (): void {
    $call = ['id' => 'call-1', 'type' => 'function', 'function' => ['name' => 'wpab__site__read', 'arguments' => '{"id":1}']];
    $this->answers = [
        [200, fakeCompletion(['content' => null, 'tool_calls' => [$call, ['id' => 'call-2'] + $call]], 'tool_calls')],
        [200, fakeCompletion(['content' => 'It is a post.'], 'stop')],
    ];
    $gateway = new AiClientModelGateway;
    $messages = [Message::user('Read post 1.')];

    $asked = $gateway->send(fakeRequest($messages));
    $messages[] = $asked->toMessage();
    $messages[] = Message::toolResults(...array_map(static fn ($call) => ToolResult::success($call, ['title' => 'Hello']), $asked->toolCalls));
    $answered = $gateway->send(fakeRequest($messages));

    [$first, $second] = $this->sent;

    expect($first['timeout'])->toEqual(45)
        ->and($first['body']['model'])->toBe('fake-1')
        ->and($first['body']['max_tokens'])->toBe(200)
        ->and($first['body']['tools'][0]['function']['name'])->toBe('wpab__site__read')
        ->and([$asked->toolCalls[0]->ability, $asked->toolCalls[0]->arguments])->toBe(['site/read', ['id' => 1]])
        ->and([$asked->usage->input, $asked->usage->output])->toBe([30, 12])
        ->and(array_column($second['body']['messages'], 'role'))->toBe(['system', 'user', 'assistant', 'tool', 'tool'])
        ->and(array_column($second['body']['messages'], 'tool_call_id'))->toBe(['call-1', 'call-2'])
        ->and($answered->text)->toBe('It is a post.')
        ->and($answered->wantsTools())->toBeFalse();
});

it('tells a failure that passes from one that does not', function (int $status, bool $retryable): void {
    $this->answers = [[$status, ['error' => ['message' => 'No.']]]];

    expect(fn () => (new AiClientModelGateway)->send(fakeRequest([Message::user('Hello')])))
        ->toThrow(fn (ModelCallException $exception) => expect($exception->retryable)->toBe($retryable));
})->with([
    'rate limit' => [429, true],
    'provider down' => [503, true],
    'refused key' => [401, false],
    'bad request' => [400, false],
]);

it('does not replace a model the provider does not have', function (): void {
    $request = new ModelRequest(new ModelRef(FakeProvider::ID, 'absent'), 'x', [Message::user('Hello')], 10, 10);

    expect(fn () => (new AiClientModelGateway)->send($request))->toThrow(ModelCallException::class)
        ->and($this->sent)->toBe([]);
});

it('asks the provider for the shape of the answer through the client of core', function (): void {
    $this->answers = [[200, fakeCompletion(['content' => '{"title":"T","tone":null}'], 'stop')]];
    $schema = [
        'type' => 'object',
        'properties' => ['title' => ['type' => 'string'], 'tone' => ['type' => ['string', 'null'], 'enum' => ['plain', null]]],
        'required' => ['title', 'tone'],
        'additionalProperties' => false,
    ];
    $request = fakeRequest([Message::user('Report.')]);

    $answer = (new AiClientModelGateway)->send(new ModelRequest($request->model, 'x', $request->messages, 200, 45, $request->tools, $schema));

    // Each provider wraps the schema its own way: what matters is that it arrives whole.
    $format = $this->sent[0]['body']['response_format'];

    expect($answer->text)->toBe('{"title":"T","tone":null}')
        ->and($format['json_schema']['schema'] ?? $format['json_schema'])->toEqual($schema);
});

it('says whether a provider of the site can be called', function (): void {
    expect((new AiClientModelGateway)->hasConfiguredProvider())->toBeTrue()
        ->and((new AiClientModelGateway(new ProviderRegistry))->hasConfiguredProvider())->toBeFalse();
});
