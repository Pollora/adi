<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Tool;

/**
 * A model asking for a tool. A request, not an authorisation.
 */
final readonly class ToolCall
{
    /**
     * @param  string  $id  Identifier the provider gave the call; its result must carry it back.
     * @param  array<string, mixed>  $arguments
     * @param  bool  $readable  False when what the model wrote could not be read: such a call never runs,
     *                          since an ability with optional inputs would act on its defaults.
     * @param  int|null  $position  Place of the answer that asked for it in the conversation, once known.
     * @param  int|null  $index  Its rank in that answer. With the position, it names a call even
     *                           when the provider gave it no identifier.
     */
    public function __construct(
        public string $id,
        public string $ability,
        public array $arguments = [],
        public bool $readable = true,
        public ?int $position = null,
        public ?int $index = null,
    ) {}

    /**
     * The same call, with its place in the conversation.
     */
    public function at(int $position, int $index): self
    {
        return new self($this->id, $this->ability, $this->arguments, $this->readable, $position, $index);
    }
}
