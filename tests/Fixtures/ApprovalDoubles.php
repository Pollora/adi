<?php

declare(strict_types=1);

namespace Pollora\Adi\Tests\Fixtures;

use DateTimeImmutable;
use Pollora\Adi\Domain\Approval\Approval;
use Pollora\Adi\Domain\Port\ApprovalStore;
use Pollora\Adi\Domain\Run\RunStatus;

/**
 * Approval requests in memory, beside the runs of RunDoubles.
 */
final class ApprovalDoubles implements ApprovalStore
{
    /** @var array<string, Approval> */
    public array $approvals = [];

    public function __construct(private readonly RunDoubles $doubles) {}

    public function request(Approval $approval): void
    {
        foreach ($this->forRun($approval->runId) as $held) {
            if ($held->position === $approval->position && $held->index === $approval->index) {
                return;
            }
        }

        $this->approvals[$approval->id] = $approval;
    }

    public function find(string $id): ?Approval
    {
        return $this->approvals[$id] ?? null;
    }

    public function forRun(string $runId): array
    {
        return array_values(array_filter($this->approvals, static fn (Approval $approval): bool => $approval->runId === $runId));
    }

    public function decide(string $id, bool $approved, int $by, DateTimeImmutable $at, string $comment, ?int $editorialOwner): bool
    {
        $held = $this->approvals[$id] ?? null;

        if ($held === null || $held->approved !== null) {
            return false;
        }

        $this->approvals[$id] = new Approval($held->id, $held->runId, $held->position, $held->index, $held->ability, $held->arguments, $held->fingerprint, $held->requestedAt, $approved, $by, $at, $comment === '' ? null : $comment, $editorialOwner);

        return true;
    }

    public function pending(int $limit): array
    {
        return array_slice(array_values(array_filter($this->approvals, fn (Approval $approval): bool => $approval->approved === null
            && $this->doubles->find($approval->runId)?->status === RunStatus::AwaitingApproval)), 0, $limit);
    }

    public function settled(DateTimeImmutable $since, int $limit): array
    {
        $settled = array_filter($this->doubles->idle(RunStatus::AwaitingApproval, $since, PHP_INT_MAX), function (string $runId): bool {
            $approvals = $this->forRun($runId);

            return $approvals !== [] && (array_any($approvals, static fn (Approval $approval): bool => $approval->approved === false)
                || array_all($approvals, static fn (Approval $approval): bool => $approval->approved === true));
        });

        return array_slice(array_values($settled), 0, $limit);
    }
}
