<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Model;

use Pollora\Adi\Domain\Tool\ToolDefinition;

/**
 * One call to one model.
 */
final readonly class ModelRequest
{
    /**
     * @param  list<Message>  $messages
     * @param  list<ToolDefinition>  $tools
     * @param  array<string, mixed>|null  $outputSchema  JSON Schema of the answer, or null for free text.
     */
    public function __construct(
        public ModelRef $model,
        public string $instructions,
        public array $messages,
        public int $maxOutputTokens,
        public int $timeoutSeconds,
        public array $tools = [],
        public ?array $outputSchema = null,
    ) {}
}
