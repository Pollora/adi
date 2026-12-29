<?php

declare(strict_types=1);

namespace Pollora\Adi\Testing;

use Pollora\Adi\Domain\Agent\TaskProfile;
use Pollora\Adi\Domain\Model\ModelPrice;
use Pollora\Adi\Domain\Model\ModelRef;
use Pollora\Adi\Domain\Port\Dispatcher;
use Pollora\Adi\Domain\Port\KillSwitch;
use Pollora\Adi\Domain\Port\ModelRouter;
use Pollora\Adi\Domain\Port\PricingSource;
use Pollora\Adi\Domain\Port\Reviewers;

/**
 * The rest of what a run asks of a site: one model and its price, a queue nobody
 * works, a kill switch and reviewers.
 *
 * @internal
 */
final class FakeSite implements Dispatcher, KillSwitch, ModelRouter, PricingSource, Reviewers
{
    /** @var array<string, true> */
    private array $stopped = [];

    public function __construct(private readonly ModelPrice $price) {}

    public function dispatch(string $runId): void {}

    public function stop(?string $agentId = null): void
    {
        $this->stopped[$agentId ?? '*'] = true;
    }

    public function resume(?string $agentId = null): void
    {
        unset($this->stopped[$agentId ?? '*']);
    }

    public function stops(string $agentId): bool
    {
        return isset($this->stopped['*']) || isset($this->stopped[$agentId]);
    }

    public function candidates(TaskProfile $profile): array
    {
        return [new ModelRef('fake', 'model')];
    }

    public function priceOf(ModelRef $model): ModelPrice
    {
        return $this->price;
    }

    public function isPerson(int $userId): bool
    {
        return $userId > 0;
    }

    public function mayApprove(int $userId): bool
    {
        return $userId > 0;
    }
}
