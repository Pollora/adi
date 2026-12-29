<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Change;

/**
 * Where a change of a changeset stands.
 */
enum ChangeStatus: string
{
    /** Written down, then the ability was called. Left so, nobody knows what happened. */
    case Applying = 'applying';

    case Applied = 'applied';

    /** The ability reported a failure: the state read back tells what it still changed. */
    case Failed = 'failed';
}
