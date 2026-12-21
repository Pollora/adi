<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Port;

use Pollora\Adi\Domain\Run\RunEvent;

/**
 * Is told what happens during a run. It watches; it never changes the outcome.
 */
interface Observer
{
    public function notify(RunEvent $event): void;
}
