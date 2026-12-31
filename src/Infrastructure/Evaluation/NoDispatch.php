<?php

declare(strict_types=1);

namespace Pollora\Adi\Infrastructure\Evaluation;

use Pollora\Adi\Domain\Port\Dispatcher;

/**
 * Sends nothing: an evaluation carries its runs itself, one after the other, on the
 * model it measures. A worker would carry them on the model of the site.
 */
final readonly class NoDispatch implements Dispatcher
{
    /**
     * {@inheritDoc}
     */
    public function dispatch(string $runId): void {}
}
