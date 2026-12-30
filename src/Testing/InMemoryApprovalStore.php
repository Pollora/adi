<?php

declare(strict_types=1);

namespace Pollora\Adi\Testing;

use DateTimeImmutable;
use Pollora\Adi\Domain\Approval\Approval;
use Pollora\Adi\Domain\Port\ApprovalStore;
use Pollora\Adi\Domain\Port\RunStore;
use Pollora\Adi\Domain\Run\RunStatus;

/**
 * Approval requests kept for the length of a test.
 */
final class InMemoryApprovalStore implements ApprovalStore
{
    /** @var array<string, Approval> */
    private array $approvals = [];

    public function __construct(private readonly RunStore $runs) {}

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

    public function decide(string $id, bool $approved, int $by, DateTimeImmutable $at, string $comment, ?int $editorialOwner, ?array $edited = null): bool
    {
        $held = $this->approvals[$id] ?? null;

        if ($held === null || $held->approved !== null) {
            return false;
        }

        $this->approvals[$id] = new Approval($held->id, $held->runId, $held->position, $held->index, $held->ability, $held->arguments, $held->fingerprint, $held->requestedAt, $approved, $by, $at, $comment === '' ? null : $comment, $editorialOwner, $edited);

        return true;
    }

    public function pending(int $limit): array
    {
        return array_slice(array_values(array_filter($this->approvals, fn (Approval $approval): bool => $approval->approved === null
            && $this->runs->find($approval->runId)?->status === RunStatus::AwaitingApproval)), 0, $limit);
    }

    public function settled(DateTimeImmutable $since, int $limit): array
    {
        $settled = array_filter($this->runs->idle(RunStatus::AwaitingApproval, $since, PHP_INT_MAX), function (string $runId): bool {
            $decisions = array_map(static fn (Approval $approval): ?bool => $approval->approved, $this->forRun($runId));

            return $decisions !== [] && (in_array(false, $decisions, true) || ! in_array(null, $decisions, true));
        });

        return array_slice(array_values($settled), 0, $limit);
    }
}
