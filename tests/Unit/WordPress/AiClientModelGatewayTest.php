<?php

declare(strict_types=1);

use Brain\Monkey;
use Brain\Monkey\Functions;
use Pollora\Adi\Domain\Exception\ModelCallException;
use Pollora\Adi\Domain\Model\Message;
use Pollora\Adi\Domain\Model\ModelRef;
use Pollora\Adi\Domain\Model\ModelRequest;
use Pollora\Adi\Domain\Model\ModelResponse;
use Pollora\Adi\Domain\Tool\ToolCall;
use Pollora\Adi\Domain\Tool\ToolDefinition;
use Pollora\Adi\Domain\Tool\ToolResult;
use Pollora\Adi\Infrastructure\WordPress\AiClientModelGateway;
use WordPress\AiClient\Messages\DTO\Message as ClientMessage;
use WordPress\AiClient\Messages\DTO\MessagePart;
use WordPress\AiClient\Messages\Enums\MessagePartChannelEnum;
use WordPress\AiClient\Messages\Enums\MessageRoleEnum;
use WordPress\AiClient\Providers\DTO\ProviderMetadata;
use WordPress\AiClient\Providers\Enums\ProviderTypeEnum;
use WordPress\AiClient\Providers\Http\Exception\ClientException;
use WordPress\AiClient\Providers\Http\Exception\NetworkException;
use WordPress\AiClient\Providers\Http\Exception\ServerException;
use WordPress\AiClient\Providers\Models\Contracts\ModelInterface;
use WordPress\AiClient\Providers\Models\DTO\ModelMetadata;
use WordPress\AiClient\Providers\ProviderRegistry;
use WordPress\AiClient\Results\DTO\Candidate;
use WordPress\AiClient\Results\DTO\GenerativeAiResult;
use WordPress\AiClient\Results\DTO\TokenUsage as ClientUsage;
use WordPress\AiClient\Results\Enums\FinishReasonEnum;
use WordPress\AiClient\Tools\DTO\FunctionCall;

require_once __DIR__.'/../../Fixtures/wordpress.php';
require_once __DIR__.'/../../Fixtures/ai-client.php';

/** @param  list<MessagePart>  $parts */
function clientResult(array $parts, ?FinishReasonEnum $reason = null, ?ClientUsage $usage = null): GenerativeAiResult
{
    return new GenerativeAiResult(
        'result-1',
        [new Candidate(new ClientMessage(MessageRoleEnum::model(), $parts), $reason ?? FinishReasonEnum::stop())],
        $usage ?? new ClientUsage(100, 20, 120),
        new ProviderMetadata('acme', 'Acme', ProviderTypeEnum::cloud()),
        new ModelMetadata('acme-1', 'Acme 1', [], []),
    );
}

/**
 * @param  list<Message>|null  $messages
 * @param  list<ToolDefinition>  $tools
 * @param  array<string, mixed>|null  $schema
 */
function modelRequest(?array $messages = null, array $tools = [], ?array $schema = null): ModelRequest
{
    return new ModelRequest(new ModelRef('acme', 'acme-1'), 'Write.', $messages ?? [Message::user('Hello')], 500, 45, $tools, $schema);
}

beforeEach(function (): void {
    Monkey\setUp();

    $this->prompt = new RecordingPrompt(clientResult([new MessagePart('Hi')]));
    Functions\when('wp_ai_client_prompt')->alias(function (array $messages): RecordingPrompt {
        $this->prompt->messages = $messages;

        return $this->prompt;
    });
    Functions\when('wp_generate_uuid4')->justReturn('0000');
    Functions\when('wp_prepare_json_schema_for_client')->alias(static fn (array $schema): array => $schema + ['prepared' => true]);

    $this->registry = Mockery::mock(ProviderRegistry::class);
    $this->registry->shouldReceive('isProviderConfigured')->andReturn(true)->byDefault();
    $this->registry->shouldReceive('getProviderModel')->with('acme', 'acme-1')->andReturn($this->model = Mockery::mock(ModelInterface::class));
    $this->gateway = new AiClientModelGateway($this->registry);
});

afterEach(function (): void {
    Monkey\tearDown();
});

it('asks exactly the model of the request, within its limits', function (): void {
    $response = $this->gateway->send(modelRequest());

    expect($this->prompt->calls['using_model'])->toBe([$this->model])
        ->and($this->prompt->calls['using_system_instruction'])->toBe(['Write.'])
        ->and($this->prompt->calls['using_max_tokens'])->toBe([500])
        ->and($this->prompt->calls['using_request_options'][0]->getTimeout())->toBe(45.0)
        ->and($this->prompt->calls)->not->toHaveKeys(['using_function_declarations', 'as_json_response', 'using_model_preference', 'using_abilities'])
        ->and($response->text)->toBe('Hi')
        ->and($response->model)->toEqual(new ModelRef('acme', 'acme-1'))
        ->and([$response->usage->input, $response->usage->output])->toBe([100, 20])
        ->and([$response->truncated, $response->refused, $response->wantsTools()])->toBe([false, false, false]);
});

it('declares abilities as functions and reads the calls back as abilities', function (): void {
    $this->prompt->result = clientResult([
        new MessagePart(new FunctionCall('c1', 'wpab__site__read', ['id' => 4])),
        new MessagePart(new FunctionCall(null, 'made_up', null)),
    ], FinishReasonEnum::toolCalls());

    $response = $this->gateway->send(modelRequest(
        tools: [new ToolDefinition('site/read', 'Read.', ['type' => 'object']), new ToolDefinition('site/ping', 'Ping.')],
        schema: ['type' => 'object'],
    ));
    [$read, $ping] = $this->prompt->calls['using_function_declarations'];

    expect([$read->getName(), $read->getParameters()])->toBe(['wpab__site__read', ['type' => 'object', 'prepared' => true]])
        ->and([$ping->getName(), $ping->getParameters()])->toBe(['wpab__site__ping', null])
        ->and($this->prompt->calls['as_json_response'])->toBe([['type' => 'object', 'prepared' => true]])
        ->and($response->toolCalls)->toEqual([new ToolCall('c1', 'site/read', ['id' => 4]), new ToolCall('adi-call-0000', 'made_up')]);
});

it('keeps arguments it cannot read, so that the ability refuses them', function (mixed $given, array $read): void {
    $this->prompt->result = clientResult([new MessagePart(new FunctionCall('c1', 'f', $given))]);

    expect($this->gateway->send(modelRequest())->toolCalls[0]->arguments)->toBe($read);
})->with([
    'nothing' => [null, []],
    'a JSON object' => ['{"id":4}', ['id' => 4]],
    'an object' => [(object) ['id' => 4], ['id' => 4]],
    'broken JSON' => ['{"id":', ['unreadable_arguments' => '{"id":']],
]);

it('sends one message per tool result, and calls without their made up id', function (): void {
    $call = new ToolCall('c1', 'site/read', ['id' => 4]);
    $unnamed = new ToolCall('adi-call-9', 'site/read');

    $this->gateway->send(modelRequest([
        Message::user('Read it'),
        Message::model('Reading.', $call, $unnamed),
        Message::toolResults(ToolResult::success($call, ['title' => 'A']), ToolResult::failure($unnamed, 'No.')),
    ]));
    [, $asked, $first, $second] = $this->prompt->messages;
    $parts = $asked->getParts();

    expect($this->prompt->messages)->toHaveCount(4)
        ->and($parts[0]->getText())->toBe('Reading.')
        ->and([$parts[1]->getFunctionCall()->getId(), $parts[1]->getFunctionCall()->getName()])->toBe(['c1', 'wpab__site__read'])
        ->and($parts[2]->getFunctionCall()->getId())->toBeNull()
        ->and($first->getRole()->isUser())->toBeTrue()
        ->and($first->getParts()[0]->getFunctionResponse()->getResponse())->toBe(['title' => 'A'])
        ->and($second->getParts()[0]->getFunctionResponse()->getId())->toBeNull()
        ->and($second->getParts()[0]->getFunctionResponse()->getResponse())->toBe(['error' => 'No.']);
});

it('sends an answer back as its provider wrote it, to the same model only', function (string $model, ?string $signature): void {
    $this->prompt->result = clientResult([new MessagePart(new FunctionCall('c1', 'f', []), null, 'signed')]);
    $first = $this->gateway->send(modelRequest());
    $answer = new ModelResponse(new ModelRef('acme', $model), '', $first->usage, $first->toolCalls, providerState: $first->providerState);

    $this->gateway->send(modelRequest([Message::user('Go'), $answer->toMessage(), Message::toolResults(ToolResult::success($first->toolCalls[0], 'ok'))]));

    expect($this->prompt->messages[1]->getParts()[0]->getThoughtSignature())->toBe($signature);
})->with([
    'the same model' => ['acme-1', 'signed'],
    'another model' => ['acme-2', null],
]);

it('keeps the reasoning of the model out of its answer and in its bill', function (): void {
    $this->prompt->result = clientResult(
        [new MessagePart('Thinking…', MessagePartChannelEnum::thought()), new MessagePart('Done')],
        usage: new ClientUsage(100, 20, 170),
    );

    $response = $this->gateway->send(modelRequest());

    expect($response->text)->toBe('Done')->and($response->usage->output)->toBe(70);
});

it('says when the answer is incomplete or was stopped', function (FinishReasonEnum $reason, bool $truncated, bool $refused): void {
    $this->prompt->result = clientResult([new MessagePart('…')], $reason);

    $response = $this->gateway->send(modelRequest());

    expect([$response->truncated, $response->refused])->toBe([$truncated, $refused]);
})->with([
    'cut at the limit' => [FinishReasonEnum::length(), true, false],
    'filtered' => [FinishReasonEnum::contentFilter(), false, true],
    'failed' => [FinishReasonEnum::error(), false, true],
]);

it('says whether a failed call is worth trying again', function (string $code, int $status, bool $retryable): void {
    $this->prompt->result = new WP_Error($code, 'Refused.', ['status' => $status]);

    expect(fn () => $this->gateway->send(modelRequest()))
        ->toThrow(fn (ModelCallException $exception) => expect($exception->retryable)->toBe($retryable));
})->with([
    'network' => ['prompt_network_error', 503, true],
    'provider down' => ['prompt_upstream_server_error', 529, true],
    'rate limit' => ['prompt_client_error', 429, true],
    'bad key' => ['prompt_client_error', 401, false],
    'AI disabled' => ['prompt_prevented', 503, false],
    'too long' => ['prompt_token_limit_reached', 400, false],
]);

it('tells a paid answer stopped at a token limit from a call that was refused', function (string $code, bool $cutShort): void {
    $this->prompt->result = new WP_Error($code, 'Stopped.', ['status' => 400]);

    expect(fn () => $this->gateway->send(modelRequest()))
        ->toThrow(fn (ModelCallException $exception) => expect($exception->cutShort)->toBe($cutShort));
})->with([
    'token limit' => ['prompt_token_limit_reached', true],
    'bad request' => ['prompt_client_error', false],
]);

it('declares an empty object of a schema as an object, not as a list', function (): void {
    $this->gateway->send(modelRequest(
        tools: [new ToolDefinition('site/list', 'List.', [
            'type' => 'object',
            'properties' => [
                'filter' => ['type' => 'object', 'properties' => []],
                'any' => [],
                'bag' => ['type' => 'array', 'items' => [], 'additionalProperties' => []],
                'rows' => ['type' => 'array', 'items' => ['anyOf' => [['type' => 'object', 'properties' => []]]]],
            ],
        ]), new ToolDefinition('site/ping', 'Ping.', ['type' => 'object', 'properties' => []])],
    ));
    [$list, $ping] = $this->prompt->calls['using_function_declarations'];

    expect(json_encode($list->getParameters()['properties']))
        ->toBe('{"filter":{"type":"object","properties":{}},"any":{},"bag":{"type":"array","items":{},"additionalProperties":{}},"rows":{"type":"array","items":{"anyOf":[{"type":"object","properties":{}}]}}}')
        ->and(json_encode($ping->getParameters()['properties']))->toBe('{}');
});

it('keeps keys out of what a failure says', function (): void {
    $this->prompt->result = new WP_Error('prompt_client_error', 'Incorrect API key provided: sk-proj-aaaaaaaaaaaa', ['status' => 401]);

    expect(fn () => $this->gateway->send(modelRequest()))
        ->toThrow(fn (ModelCallException $exception) => expect($exception->getMessage())->toContain('[redacted]')->not->toContain('aaaaaaaa'));
});

it('asks no provider the site has not configured', function (): void {
    $this->registry->shouldReceive('isProviderConfigured')->andReturn(false);

    expect(fn () => $this->gateway->send(modelRequest()))->toThrow(ModelCallException::class, 'not configured')
        ->and($this->prompt->calls)->toBe([]);
});

/** A provider whose list of models fails as it is told to. */
final class UnlistableProvider
{
    public static ?Throwable $failure = null;

    public static function modelMetadataDirectory(): object
    {
        return new class
        {
            public function listModelMetadata(): array
            {
                return UnlistableProvider::$failure instanceof Throwable ? throw UnlistableProvider::$failure : [];
            }
        };
    }
}

it('tells a provider it cannot reach from one that is not configured', function (?Throwable $failure, bool $retryable): void {
    UnlistableProvider::$failure = $failure;
    $this->registry->shouldReceive('isProviderConfigured')->andReturn(false);
    $this->registry->shouldReceive('getProviderClassName')->with('acme')->andReturn(UnlistableProvider::class);

    expect(fn () => $this->gateway->send(modelRequest()))
        ->toThrow(fn (ModelCallException $exception) => expect($exception->retryable)->toBe($retryable));
})->with([
    'network' => [fn () => new NetworkException('Timed out.'), true],
    'provider down' => [fn () => new ServerException('Overloaded.', 529), true],
    'rate limit' => [fn () => new ClientException('Too many.', 429), true],
    'bad key' => [fn () => new ClientException('Unauthorized.', 401), false],
    'listed all the same' => [null, false],
]);

it('tries again a call whose client lost the network', function (): void {
    $registry = Mockery::mock(ProviderRegistry::class);
    $registry->shouldReceive('isProviderConfigured')->andReturn(true);
    $registry->shouldReceive('getProviderModel')->andThrow(new NetworkException('Timed out.'));
    $this->gateway = new AiClientModelGateway($registry);

    expect(fn () => $this->gateway->send(modelRequest()))
        ->toThrow(fn (ModelCallException $exception) => expect($exception->retryable)->toBeTrue());
});

it('turns whatever the client throws into a failed call', function (): void {
    $this->registry->shouldReceive('isProviderConfigured')->andThrow(new RuntimeException('No such provider.'));

    expect(fn () => $this->gateway->send(modelRequest()))->toThrow(ModelCallException::class, 'No such provider.');
});
