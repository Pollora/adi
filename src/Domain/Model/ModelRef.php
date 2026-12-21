<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Model;

/**
 * One exact model of one provider.
 */
final readonly class ModelRef
{
    public function __construct(public string $provider, public string $model) {}
}
