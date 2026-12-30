<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Port;

use Pollora\Adi\Domain\Tool\OfferedAbility;

/**
 * The abilities a developer offers to agents created in the admin.
 */
interface AbilityCatalog
{
    /**
     * @return list<OfferedAbility>
     */
    public function offered(): array;
}
