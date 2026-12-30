<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Port;

use DateTimeImmutable;
use Pollora\Adi\Domain\Approval\Approval;

/**
 * Keeps what waited for a person, and what they decided: the proof of human review.
 */
interface ApprovalStore
{
    /**
     * Ask for a decision. A place already asked about is left as it is.
     */
    public function request(Approval $approval): void;

    public function find(string $id): ?Approval;

    /**
     * The requests of a run, in the order of the conversation.
     *
     * @return list<Approval>
     */
    public function forRun(string $runId): array;

    /**
     * Write a decision, only if there is none: the first one stands.
     *
     * @param  array<array-key, mixed>|null  $edited  Arguments put in place of those asked, kept with the decision.
     * @return bool False when the request was already decided, or does not exist.
     */
    public function decide(string $id, bool $approved, int $by, DateTimeImmutable $at, string $comment, ?int $editorialOwner, ?array $edited = null): bool;

    /**
     * The requests somebody can decide now, oldest first: those of runs still waiting.
     *
     * @return list<Approval>
     */
    public function pending(int $limit): array;

    /**
     * The runs still waiting although nothing is left to decide, or one call was refused,
     * that nothing has changed since a moment, longest idle first.
     *
     * Never a run that still waits for a person: those may be many, and must not hide
     * the others.
     *
     * @return list<string>
     */
    public function settled(DateTimeImmutable $since, int $limit): array;
}
