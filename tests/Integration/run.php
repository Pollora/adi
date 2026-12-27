<?php

declare(strict_types=1);

use Pollora\Adi\Domain\Agent\Trigger;
use Pollora\Adi\Domain\Run\IdempotencyKey;
use Pollora\Adi\Domain\Run\Run;

/** A new run of an agent. */
function integrationRun(string $agent): Run
{
    return Run::queue(wp_generate_uuid4(), $agent, Trigger::manual(), IdempotencyKey::for($agent, Trigger::manual()), new DateTimeImmutable);
}
