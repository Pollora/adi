<?php

declare(strict_types=1);

namespace Pollora\Adi\Testing;

use Pollora\Adi\Domain\Tool\ToolCall;

/**
 * One answer of the fake model, written in advance.
 */
final readonly class FakeResponse
{
    /**
     * @param  list<array{ability: string, arguments: array<string, mixed>}>  $calls
     */
    private function __construct(
        public string $text = '',
        public array $calls = [],
        public ?string $failure = null,
    ) {}

    public static function text(string $text): self
    {
        return new self($text);
    }

    /**
     * A structured answer, as an agent with #[Output] expects.
     *
     * @param  array<array-key, mixed>  $values
     */
    public static function json(array $values): self
    {
        return new self(json_encode($values, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /**
     * The model asks for an ability.
     *
     * @param  array<string, mixed>  $arguments
     */
    public static function toolCall(string $ability, array $arguments = []): self
    {
        return new self(calls: [['ability' => $ability, 'arguments' => $arguments]]);
    }

    /**
     * The same answer, asking for one more ability.
     *
     * @param  array<string, mixed>  $arguments
     */
    public function andToolCall(string $ability, array $arguments = []): self
    {
        return new self($this->text, [...$this->calls, ['ability' => $ability, 'arguments' => $arguments]], $this->failure);
    }

    /**
     * The provider fails, for good: the run ends with this reason.
     */
    public static function failure(string $reason): self
    {
        return new self(failure: $reason);
    }

    /**
     * @param  int  $answer  Rank of the answer, so that no two calls share an id.
     * @return list<ToolCall>
     */
    public function toolCalls(int $answer): array
    {
        return array_map(
            static fn (array $call, int $index): ToolCall => new ToolCall("fake-{$answer}-{$index}", $call['ability'], $call['arguments']),
            $this->calls,
            array_keys($this->calls),
        );
    }
}
