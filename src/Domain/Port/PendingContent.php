<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Port;

use DateTimeImmutable;

/**
 * Changes proposed by dry runs and not applied: kept apart from the rest of the
 * retention, so that someone can still read and apply them.
 */
interface PendingContent
{
    /**
     * Discard the changes proposed up to a moment: their content is erased with them.
     *
     * @return bool Whether some may be left.
     */
    public function discardPending(DateTimeImmutable $proposedBefore, int $limit): bool;
}
