<?php

declare(strict_types=1);

namespace Pollora\Adi\Tests\Fixtures\Agents;

use Pollora\Adi\BaseAgent;

final class Nameless extends BaseAgent
{
    public function instructions(): string
    {
        return 'Do something.';
    }
}
