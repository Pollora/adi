<?php

declare(strict_types=1);

/*
 * A provider that speaks the OpenAI-compatible protocol of the AI Client, so that
 * what adi sends goes through the real classes of core. Its HTTP requests are
 * answered by the test, through `pre_http_request`.
 */

use WordPress\AiClient\AiClient;
use WordPress\AiClient\Providers\ApiBasedImplementation\AbstractApiProvider;
use WordPress\AiClient\Providers\ApiBasedImplementation\ListModelsApiBasedProviderAvailability;
use WordPress\AiClient\Providers\Contracts\ModelMetadataDirectoryInterface;
use WordPress\AiClient\Providers\Contracts\ProviderAvailabilityInterface;
use WordPress\AiClient\Providers\DTO\ProviderMetadata;
use WordPress\AiClient\Providers\Enums\ProviderTypeEnum;
use WordPress\AiClient\Providers\Http\DTO\ApiKeyRequestAuthentication;
use WordPress\AiClient\Providers\Http\DTO\Request;
use WordPress\AiClient\Providers\Http\DTO\Response;
use WordPress\AiClient\Providers\Http\Enums\HttpMethodEnum;
use WordPress\AiClient\Providers\Http\Enums\RequestAuthenticationMethod;
use WordPress\AiClient\Providers\Models\Contracts\ModelInterface;
use WordPress\AiClient\Providers\Models\DTO\ModelMetadata;
use WordPress\AiClient\Providers\Models\DTO\SupportedOption;
use WordPress\AiClient\Providers\Models\Enums\CapabilityEnum;
use WordPress\AiClient\Providers\Models\Enums\OptionEnum;
use WordPress\AiClient\Providers\OpenAiCompatibleImplementation\AbstractOpenAiCompatibleModelMetadataDirectory;
use WordPress\AiClient\Providers\OpenAiCompatibleImplementation\AbstractOpenAiCompatibleTextGenerationModel;

final class FakeProvider extends AbstractApiProvider
{
    public const string ID = 'adi-fake';

    public const string URL = 'https://api.adi-fake.test/v1';

    /** Register the provider on the site, with a key that opens nothing. */
    public static function install(): void
    {
        $registry = AiClient::defaultRegistry();

        if (! $registry->hasProvider(self::ID)) {
            $registry->registerProvider(self::class);
        }

        $registry->setProviderRequestAuthentication(self::ID, new ApiKeyRequestAuthentication('not-a-key'));
    }

    protected static function baseUrl(): string
    {
        return self::URL;
    }

    protected static function createModel(ModelMetadata $modelMetadata, ProviderMetadata $providerMetadata): ModelInterface
    {
        return new class($modelMetadata, $providerMetadata) extends AbstractOpenAiCompatibleTextGenerationModel
        {
            protected function createRequest(HttpMethodEnum $method, string $path, array $headers = [], $data = null): Request
            {
                return new Request($method, FakeProvider::url($path), $headers, $data, $this->getRequestOptions());
            }
        };
    }

    protected static function createProviderMetadata(): ProviderMetadata
    {
        return new ProviderMetadata(self::ID, 'adi fake', ProviderTypeEnum::cloud(), null, RequestAuthenticationMethod::apiKey());
    }

    protected static function createProviderAvailability(): ProviderAvailabilityInterface
    {
        return new ListModelsApiBasedProviderAvailability(self::modelMetadataDirectory());
    }

    protected static function createModelMetadataDirectory(): ModelMetadataDirectoryInterface
    {
        return new class extends AbstractOpenAiCompatibleModelMetadataDirectory
        {
            protected function createRequest(HttpMethodEnum $method, string $path, array $headers = [], $data = null): Request
            {
                return new Request($method, FakeProvider::url($path), $headers, $data);
            }

            protected function parseResponseToModelMetadataList(Response $response): array
            {
                return [new ModelMetadata(
                    'fake-1',
                    'Fake 1',
                    [CapabilityEnum::textGeneration(), CapabilityEnum::chatHistory()],
                    array_map(
                        static fn (OptionEnum $option): SupportedOption => new SupportedOption($option),
                        [OptionEnum::systemInstruction(), OptionEnum::maxTokens(), OptionEnum::functionDeclarations(), OptionEnum::inputModalities(), OptionEnum::outputModalities()],
                    ),
                )];
            }
        };
    }
}
