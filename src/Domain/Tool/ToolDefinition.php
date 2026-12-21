<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Tool;

/**
 * An ability as it is offered to a model.
 */
final readonly class ToolDefinition
{
    /**
     * @param  string  $ability  Full ability name, `namespace/slug`.
     * @param  array<string, mixed>  $inputSchema  JSON Schema of the input; empty when there is none.
     */
    public function __construct(
        public string $ability,
        public string $description,
        public array $inputSchema = [],
        public ToolEffect $effect = ToolEffect::Unknown,
    ) {}
}
