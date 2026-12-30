<?php

declare(strict_types=1);

namespace Pollora\Adi\Infrastructure\WordPress;

use Pollora\Adi\Domain\Exception\ModelCallException;
use Pollora\Adi\Domain\Model\Message;
use Pollora\Adi\Domain\Model\MessageRole;
use Pollora\Adi\Domain\Model\ModelRef;
use Pollora\Adi\Domain\Model\ModelRequest;
use Pollora\Adi\Domain\Model\ModelResponse;
use Pollora\Adi\Domain\Model\TokenUsage;
use Pollora\Adi\Domain\Port\ModelGateway;
use Pollora\Adi\Domain\Tool\ToolCall;
use Pollora\Adi\Domain\Tool\ToolDefinition;
use Pollora\Adi\Domain\Tool\ToolResult;
use stdClass;
use Throwable;
use WordPress\AiClient\AiClient;
use WordPress\AiClient\Messages\DTO\Message as ClientMessage;
use WordPress\AiClient\Messages\DTO\MessagePart;
use WordPress\AiClient\Messages\Enums\MessageRoleEnum;
use WordPress\AiClient\Providers\Http\DTO\RequestOptions;
use WordPress\AiClient\Providers\Http\Exception\ClientException;
use WordPress\AiClient\Providers\Http\Exception\NetworkException;
use WordPress\AiClient\Providers\Http\Exception\ServerException;
use WordPress\AiClient\Providers\Models\DTO\ModelMetadata;
use WordPress\AiClient\Providers\Models\DTO\SupportedOption;
use WordPress\AiClient\Providers\Models\Enums\CapabilityEnum;
use WordPress\AiClient\Providers\ProviderRegistry;
use WordPress\AiClient\Results\DTO\GenerativeAiResult;
use WordPress\AiClient\Tools\DTO\FunctionCall;
use WordPress\AiClient\Tools\DTO\FunctionDeclaration;
use WordPress\AiClient\Tools\DTO\FunctionResponse;
use WP_Error;

/**
 * Calls a model through the AI Client of WordPress.
 *
 * The model is pinned: the client would otherwise replace one that is not
 * available with any other it can reach, including a provider the site did not
 * allow for this data. Tools are declared to the model and never run by the
 * client, so that rights, approvals and budget are checked between two calls.
 */
final class AiClientModelGateway implements ModelGateway
{
    /** The naming core gives abilities offered to a model. */
    private const string ABILITY_PREFIX = 'wpab__';

    /** Marks an id made up here, for a provider that gives its calls none. */
    private const string MADE_UP_ID = 'adi-call-';

    /** Client errors that pass: timeout, conflict, too early, rate limit. */
    private const array PASSING_STATUSES = [408, 409, 425, 429];

    private const int ERROR_DETAIL_LENGTH = 500;

    /** The error core gives for an answer stopped at a limit of the model. */
    private const string STOPPED_AT_LIMIT = 'prompt_token_limit_reached';

    /**
     * @param  ProviderRegistry|null  $registry  The providers of the site; those of the AI Client by default.
     */
    public function __construct(private readonly ?ProviderRegistry $registry = null) {}

    /**
     * Whether any provider of the site is set up to be called. Asking may call the
     * provider: keep the answer a while rather than asking on each page.
     */
    public function hasConfiguredProvider(): bool
    {
        try {
            $registry = $this->registry ?? AiClient::defaultRegistry();

            foreach ($registry->getRegisteredProviderIds() as $provider) {
                if ($registry->isProviderConfigured($provider)) {
                    return true;
                }
            }
        } catch (Throwable $error) {
            error_log(sprintf('adi: the AI providers cannot be asked (%s)', $error::class));
        }

        return false;
    }

    /**
     * The providers set up on the site, with their models an agent can use: those that
     * write text and call tools. Models are null when the provider does not answer.
     * Asking calls the providers: keep the answer a while.
     *
     * @return list<array{id: string, name: string, models: list<array{id: string, name: string}>|null}>
     */
    public function providers(): array
    {
        $providers = [];

        try {
            $registry = $this->registry ?? AiClient::defaultRegistry();
            $ids = $registry->getRegisteredProviderIds();
        } catch (Throwable $error) {
            error_log(sprintf('adi: the AI providers cannot be asked (%s)', $error::class));

            return [];
        }

        foreach ($ids as $id) {
            $name = $id;
            $models = null;

            try {
                if (! $registry->isProviderConfigured($id)) {
                    continue;
                }

                $class = $registry->getProviderClassName($id);
                $name = $class::metadata()->getName();
                $models = [];

                foreach ($class::modelMetadataDirectory()->listModelMetadata() as $model) {
                    if ($this->canCallTools($model)) {
                        $models[] = ['id' => $model->getId(), 'name' => $model->getName()];
                    }
                }
            } catch (Throwable $error) {
                error_log(sprintf('adi: the models of "%s" cannot be listed (%s)', $id, $error::class));
                $models = null;
            }

            $providers[] = ['id' => $id, 'name' => $name, 'models' => $models];
        }

        return $providers;
    }

    /**
     * {@inheritDoc}
     */
    public function send(ModelRequest $request): ModelResponse
    {
        $model = $request->model;
        $functions = $this->functionNames($request->tools);

        try {
            $registry = $this->registry ?? AiClient::defaultRegistry();

            if (! $registry->isProviderConfigured($model->provider)) {
                throw $this->unconfigured($registry, $model);
            }

            $options = new RequestOptions;
            $options->setTimeout((float) $request->timeoutSeconds);

            $prompt = wp_ai_client_prompt(array_merge(...array_map(
                fn (Message $message): array => $this->clientMessages($message, $model),
                $request->messages,
            )))
                ->using_model($registry->getProviderModel($model->provider, $model->model))
                ->using_system_instruction($request->instructions)
                ->using_max_tokens($request->maxOutputTokens)
                ->using_request_options($options);

            if ($request->tools !== []) {
                $prompt = $prompt->using_function_declarations(...array_map($this->declaration(...), $request->tools));
            }

            if ($request->outputSchema !== null) {
                $prompt = $prompt->as_json_response($this->schema($request->outputSchema));
            }

            $result = $prompt->generate_text_result();

            if ($result instanceof WP_Error) {
                throw $this->failure($model, $result);
            }

            return $this->response($result, $functions);
        } catch (ModelCallException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            $detail = $this->detail($exception->getMessage());

            throw $this->passing($exception)
                ? ModelCallException::temporary($model, $detail, $exception)
                : ModelCallException::permanent($model, $detail, $exception);
        }
    }

    private function canCallTools(ModelMetadata $model): bool
    {
        $writes = array_filter($model->getSupportedCapabilities(), static fn (CapabilityEnum $capability): bool => $capability->isTextGeneration());
        $tools = array_filter($model->getSupportedOptions(), static fn (SupportedOption $option): bool => $option->getName()->isFunctionDeclarations());

        return $writes !== [] && $tools !== [];
    }

    /**
     * The registry says no for a list of models it could not fetch as it does for a
     * missing key: the list is asked again to tell an outage from the latter.
     */
    private function unconfigured(ProviderRegistry $registry, ModelRef $model): ModelCallException
    {
        try {
            $registry->getProviderClassName($model->provider)::modelMetadataDirectory()->listModelMetadata();
        } catch (Throwable $exception) {
            if ($this->passing($exception)) {
                return ModelCallException::temporary($model, $this->detail($exception->getMessage()), $exception);
            }
        }

        return ModelCallException::permanent($model, 'the provider is not configured on this site.');
    }

    /**
     * Whether what the client threw can be gone on the next try.
     */
    private function passing(Throwable $exception): bool
    {
        return $exception instanceof NetworkException
            || $exception instanceof ServerException
            || ($exception instanceof ClientException && in_array($exception->getCode(), self::PASSING_STATUSES, true));
    }

    /**
     * The function name of each tool offered, to read the calls back.
     *
     * @param  list<ToolDefinition>  $tools
     * @return array<string, string> Ability by function name.
     */
    private function functionNames(array $tools): array
    {
        $names = [];

        foreach ($tools as $tool) {
            $names[$this->functionName($tool->ability)] = $tool->ability;
        }

        return $names;
    }

    /**
     * A name that is not an ability came from a model, which made it up: it is kept as it was.
     */
    private function functionName(string $ability): string
    {
        return str_contains($ability, '/') ? self::ABILITY_PREFIX.str_replace('/', '__', $ability) : $ability;
    }

    /**
     * A tool as the client declares it.
     */
    private function declaration(ToolDefinition $tool): FunctionDeclaration
    {
        return new FunctionDeclaration(
            $this->functionName($tool->ability),
            $tool->description,
            $tool->inputSchema === [] ? null : $this->schema($tool->inputSchema),
        );
    }

    /**
     * A schema cleared of what only WordPress understands, where core knows how.
     *
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     */
    private function schema(array $schema): array
    {
        return $this->objects(function_exists('wp_prepare_json_schema_for_client') ? wp_prepare_json_schema_for_client($schema) : $schema);
    }

    /**
     * PHP writes an empty object as `[]`, which is no schema: abilities with no
     * property to declare often give one.
     *
     * @param  array<array-key, mixed>  $schema
     * @return array<string, mixed>
     */
    private function objects(array $schema): array
    {
        if (($schema['properties'] ?? null) === []) {
            $schema['properties'] = new stdClass;
        } elseif (is_array($schema['properties'] ?? null)) {
            $schema['properties'] = array_map($this->subschema(...), $schema['properties']);
        }

        foreach (['items', 'additionalProperties'] as $keyword) {
            if (($schema[$keyword] ?? null) === [] || (is_array($schema[$keyword] ?? null) && ! array_is_list($schema[$keyword]))) {
                $schema[$keyword] = $this->subschema($schema[$keyword]);
            }
        }

        foreach (['anyOf', 'oneOf', 'allOf'] as $keyword) {
            if (is_array($schema[$keyword] ?? null)) {
                $schema[$keyword] = array_map($this->subschema(...), $schema[$keyword]);
            }
        }

        /** @var array<string, mixed> $schema */
        return $schema;
    }

    /**
     * A schema inside another one: an empty one allows anything, and is an object too.
     */
    private function subschema(mixed $schema): mixed
    {
        return match (true) {
            $schema === [] => new stdClass,
            is_array($schema) => $this->objects($schema),
            default => $schema,
        };
    }

    /**
     * One message of adi is one of the client, except tool results: some providers
     * take only one of them in a message.
     *
     * @return list<ClientMessage>
     */
    private function clientMessages(Message $message, ModelRef $model): array
    {
        return match ($message->role) {
            MessageRole::User => [new ClientMessage(MessageRoleEnum::user(), [new MessagePart($message->text)])],
            MessageRole::Model => [$this->modelMessage($message, $model)],
            MessageRole::Tool => array_map($this->resultMessage(...), $message->toolResults),
        };
    }

    /**
     * What a model said earlier: as its provider wrote it when the same model is asked again.
     */
    private function modelMessage(Message $message, ModelRef $model): ClientMessage
    {
        // A stored state that no longer has the shape of the client, after an update, is rebuilt below.
        if ($message->providerState !== null && $message->providerStateOf == $model && ClientMessage::isArrayShape($message->providerState)) {
            return ClientMessage::fromArray($message->providerState);
        }

        $parts = $message->text === '' ? [] : [new MessagePart($message->text)];

        foreach ($message->toolCalls as $call) {
            $parts[] = new MessagePart(new FunctionCall($this->providerId($call->id), $this->functionName($call->ability), $call->arguments));
        }

        return new ClientMessage(MessageRoleEnum::model(), $parts);
    }

    /**
     * What a tool gave back, as the client sends it.
     */
    private function resultMessage(ToolResult $result): ClientMessage
    {
        return new ClientMessage(MessageRoleEnum::user(), [new MessagePart(new FunctionResponse(
            $this->providerId($result->callId),
            $this->functionName($result->ability),
            $result->failed() ? ['error' => $result->error] : $result->content,
        ))]);
    }

    /**
     * The id the provider gave the call, if it gave one.
     */
    private function providerId(string $id): ?string
    {
        return str_starts_with($id, self::MADE_UP_ID) ? null : $id;
    }

    /**
     * Read the answer of the client.
     *
     * @param  array<string, string>  $functions  Ability by function name.
     */
    private function response(GenerativeAiResult $result, array $functions): ModelResponse
    {
        $candidate = $result->getCandidates()[0];
        $reason = $candidate->getFinishReason();
        $text = '';
        $calls = [];

        foreach ($candidate->getMessage()->getParts() as $part) {
            $call = $part->getFunctionCall();

            if ($call instanceof FunctionCall) {
                $name = (string) $call->getName();
                $calls[] = new ToolCall($call->getId() ?? self::MADE_UP_ID.wp_generate_uuid4(), $functions[$name] ?? $name, $this->arguments($call->getArgs()), $this->readable($call->getArgs()));
            } elseif ($part->getChannel()->isContent()) {
                $text .= (string) $part->getText();
            }
        }

        $usage = $result->getTokenUsage();

        return new ModelResponse(
            new ModelRef($result->getProviderMetadata()->getId(), $result->getModelMetadata()->getId()),
            $text,
            // A provider may leave reasoning out of the completion count and keep it in the total.
            new TokenUsage($usage->getPromptTokens(), max($usage->getCompletionTokens(), $usage->getTotalTokens() - $usage->getPromptTokens())),
            $calls,
            truncated: $reason->isLength(),
            refused: $reason->isContentFilter() || $reason->isError(),
            providerState: $candidate->getMessage()->toArray(),
        );
    }

    /**
     * The arguments of a call. What cannot be read is kept, for the journal and the replay.
     *
     * @return array<string, mixed>
     */
    private function arguments(mixed $arguments): array
    {
        if ($arguments === null || $arguments === '') {
            return [];
        }

        return $this->readable($arguments)
            ? (array) (is_string($arguments) ? json_decode($arguments, true) : $arguments)
            : ['unreadable_arguments' => $arguments];
    }

    /**
     * Whether what the model wrote as arguments can be read.
     */
    private function readable(mixed $arguments): bool
    {
        return ! is_string($arguments) || $arguments === '' || is_array(json_decode($arguments, true));
    }

    /**
     * Say whether trying again can help, from the code of the client.
     */
    private function failure(ModelRef $model, WP_Error $error): ModelCallException
    {
        $code = (string) $error->get_error_code();
        $data = $error->get_error_data();
        $status = is_array($data) ? (int) ($data['status'] ?? 0) : 0;
        $detail = sprintf('%s (%s %d)', $this->detail($error->get_error_message()), $code, $status);

        // Some providers, Anthropic's among them, throw on a token limit rather than
        // return what they have: core then gives an error.
        if ($code === self::STOPPED_AT_LIMIT) {
            return ModelCallException::cutShort($model, $detail);
        }

        $passing = in_array($code, ['prompt_network_error', 'prompt_upstream_server_error'], true)
            || ($code === 'prompt_client_error' && in_array($status, self::PASSING_STATUSES, true));

        return $passing ? ModelCallException::temporary($model, $detail) : ModelCallException::permanent($model, $detail);
    }

    /**
     * The words of a provider, cut and cleared of anything that looks like a key: they end in a journal.
     */
    private function detail(string $message): string
    {
        $clear = (string) preg_replace('/\b(?:sk-|key-|AIza|Bearer )[A-Za-z0-9_*.\-]{8,}/', '[redacted]', $message);

        return mb_substr($clear, 0, self::ERROR_DETAIL_LENGTH);
    }
}
