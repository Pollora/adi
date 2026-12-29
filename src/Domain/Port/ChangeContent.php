<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Port;

use DateTimeImmutable;

/**
 * What the changesets of ended runs still hold: kept longer than the rest, to undo.
 */
interface ChangeContent
{
    /**
     * Erase the arguments and states of changes of runs ended up to a moment. What was
     * changed, by which ability and the fingerprint stay: it can no longer be undone.
     *
     * @return bool Whether some may be left.
     */
    public function eraseChanges(DateTimeImmutable $endedBefore, int $limit): bool;
}
