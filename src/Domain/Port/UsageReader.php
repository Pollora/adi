<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Port;

use DateTimeImmutable;
use Pollora\Adi\Domain\Usage\UsageRow;

/**
 * Totals what the journal holds, for reports. Every run of the period counts.
 */
interface UsageReader
{
    /**
     * The runs started from the first moment, up to the second excluded.
     *
     * @return list<UsageRow> By agent, then mission.
     */
    public function between(DateTimeImmutable $from, DateTimeImmutable $until): array;
}
