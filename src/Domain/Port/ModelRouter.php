<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Port;

use Pollora\Adi\Domain\Agent\TaskProfile;
use Pollora\Adi\Domain\Model\ModelRef;

/**
 * Chooses the models a task may use. An agent never names one.
 */
interface ModelRouter
{
    /**
     * The models to try, best first. None when no configured model may do this task.
     *
     * @return list<ModelRef>
     */
    public function candidates(TaskProfile $profile): array;
}
