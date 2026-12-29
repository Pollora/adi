<?php

declare(strict_types=1);

namespace Pollora\Adi\Testing;

use Pollora\Adi\Domain\Exception\ModelCallException;
use Pollora\Adi\Domain\Model\ModelRequest;
use Pollora\Adi\Domain\Model\ModelResponse;
use Pollora\Adi\Domain\Model\TokenUsage;
use Pollora\Adi\Domain\Port\ModelGateway;

/**
 * Gives the responses written in advance, in order, and keeps what it was asked.
 */
final class FakeModelGateway implements ModelGateway
{
    /** Tokens every fake answer reports. */
    public const int INPUT_TOKENS = 1000;

    public const int OUTPUT_TOKENS = 100;

    /** @var list<ModelRequest> */
    public array $requests = [];

    private int $given = 0;

    /**
     * @param  list<FakeResponse>  $responses
     * @param  list<FakeUsageException>  $errors  Where a misuse is kept: a run swallows what its adapters throw.
     */
    public function __construct(private array $responses, private array &$errors) {}

    public function send(ModelRequest $request): ModelResponse
    {
        $this->requests[] = $request;
        $response = array_shift($this->responses);

        if ($response === null) {
            throw $this->errors[] = FakeUsageException::noResponseLeft();
        }

        if ($response->failure !== null) {
            throw ModelCallException::permanent($request->model, $response->failure);
        }

        return new ModelResponse($request->model, $response->text, new TokenUsage(self::INPUT_TOKENS, self::OUTPUT_TOKENS), $response->toolCalls(++$this->given));
    }
}
