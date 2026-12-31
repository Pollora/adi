<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Port;

use DateTimeImmutable;
use Pollora\Adi\Domain\Insights\RunFacts;

/**
 * Reads the facts of many runs at once, for statistics.
 */
interface RunFactReader
{
    /**
     * The runs queued since then, dry runs left out: they write nothing and are not the
     * work of the site. Newest first, at most the limit.
     *
     * @return list<RunFacts>
     */
    public function since(DateTimeImmutable $since, int $limit): array;
}
