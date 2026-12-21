<?php

declare(strict_types=1);

namespace Pollora\Adi\Tests\Fixtures\Agents;

use Pollora\Adi\Attributes\Agent;
use Pollora\Adi\BaseAgent;

#[Agent('translator')]
final class AnotherTranslator extends BaseAgent
{
    public function instructions(): string
    {
        return 'Translate.';
    }
}
