<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Port;

use Pollora\Adi\Domain\Run\Run;
use Pollora\Adi\Domain\Run\RunStatus;

/**
 * Lists runs for who reads them, apart from what carries them.
 */
interface RunReader
{
    /**
     * The runs, newest first, in an order that is the same from one page to the next.
     *
     * @return list<Run>
     */
    public function page(?string $agentId, ?RunStatus $status, int $limit, int $offset): array;

    public function count(?string $agentId, ?RunStatus $status): int;
}
