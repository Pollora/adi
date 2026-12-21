<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Model;

/**
 * One exact model of one provider.
 */
final readonly class ModelRef
{
    /**
     * Both names are the ones the client uses, such as `anthropic` and a dated model id.
     */
    public function __construct(public string $provider, public string $model) {}
}
