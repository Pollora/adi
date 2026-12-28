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
     */
    public function __construct(
        public string $id,
        public string $ability,
        public array $arguments = [],
        public bool $readable = true,
    ) {}
}
