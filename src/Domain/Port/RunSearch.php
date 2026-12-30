<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Port;

use Pollora\Adi\Domain\Run\Run;
use Pollora\Adi\Domain\Run\RunFilter;

/**
 * Finds runs for who reads them.
 */
interface RunSearch
{
    /**
     * The runs the filter keeps, newest first, in an order that is the same from one
     * page to the next.
     *
     * @return list<Run>
     */
    public function matching(RunFilter $filter, int $limit, int $offset): array;

    public function total(RunFilter $filter): int;
}
