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
     * @param  bool  $reversible  Whether what it writes is recorded and can be undone.
     * @param  bool  $untrusted  Whether it returns what third parties wrote, such as comments or orders.
     */
    public function __construct(
        public string $ability,
        public string $description,
        public array $inputSchema = [],
        public ToolEffect $effect = ToolEffect::Unknown,
        public bool $reversible = true,
        public bool $untrusted = false,
    ) {}
}
