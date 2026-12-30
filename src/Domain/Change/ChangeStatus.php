<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Change;

/**
 * Where a change of a changeset stands.
 */
enum ChangeStatus: string
{
    /** Proposed by a dry run: nothing was written. */
    case Pending = 'pending';

    /** Proposed, and no longer to be applied. Its content is erased. */
    case Discarded = 'discarded';

    /** Written down, then the ability was called. Left so, nobody knows what happened. */
    case Applying = 'applying';

    case Applied = 'applied';

    /** The ability reported a failure: the state read back tells what it still changed. */
    case Failed = 'failed';

    /** Being put back. Left so, the undo stopped part way and can be asked again. */
    case Undoing = 'undoing';

    case Undone = 'undone';
}
