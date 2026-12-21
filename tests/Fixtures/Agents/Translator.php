<?php

declare(strict_types=1);

namespace Pollora\Adi\Tests\Fixtures\Agents;

use Pollora\Adi\Attributes\Agent;
use Pollora\Adi\BaseAgent;

/**
 * The smallest agent, created with a dependency.
 */
#[Agent('translator')]
final class Translator extends BaseAgent
{
    public function __construct(private readonly string $language = 'French') {}

    public function instructions(): string
    {
        return "Translate to {$this->language}.";
    }
}
