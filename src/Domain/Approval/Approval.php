<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Approval;

use DateTimeImmutable;
use Pollora\Adi\Domain\Tool\ToolCall;
use Pollora\Adi\Domain\Uuid;

/**
 * One call of a tool that waits for a person, and what that person decided.
 *
 * It is named by its place in the conversation: the answer that asked for it,
 * then the rank of the call in that answer. A provider id may be empty.
 */
final readonly class Approval
{
    /**
     * @param  array<array-key, mixed>  $arguments  Exactly what the tool would be given: what the person reads.
     * @param  string  $fingerprint  What was asked, so that nothing else runs on this decision.
     * @param  bool|null  $approved  Null while nobody decided.
     * @param  int|null  $editorialOwner  Who takes editorial responsibility for an approved change.
     * @param  array<array-key, mixed>|null  $editedArguments  What the person who approved made of the arguments; null when
     *                                                         left as asked. `$arguments` stays what the agent asked.
     */
    public function __construct(
        public string $id,
        public string $runId,
        public int $position,
        public int $index,
        public string $ability,
        public array $arguments,
        public string $fingerprint,
        public DateTimeImmutable $requestedAt,
        public ?bool $approved = null,
        public ?int $decidedBy = null,
        public ?DateTimeImmutable $decidedAt = null,
        public ?string $comment = null,
        public ?int $editorialOwner = null,
        public ?array $editedArguments = null,
    ) {}

    /**
     * A call that waits, not yet decided.
     */
    public static function of(string $runId, int $position, int $index, ToolCall $call, DateTimeImmutable $at): self
    {
        return new self(Uuid::v4(), $runId, $position, $index, $call->ability, $call->arguments, self::fingerprintOf($call), $at);
    }

    /**
     * Whether a person approved exactly this call.
     */
    public function allows(ToolCall $call): bool
    {
        return $this->approved === true && $this->asked($call);
    }

    /**
     * The call to make once approved: the one asked, or with the arguments the person
     * put in their place.
     */
    public function approvedCall(ToolCall $call): ToolCall
    {
        if ($this->editedArguments === null || ! $this->allows($call)) {
            return $call;
        }

        /** @var array<string, mixed> $arguments */
        $arguments = $this->editedArguments;

        return new ToolCall($call->id, $call->ability, $arguments, $call->readable, $call->position, $call->index);
    }

    /**
     * Whether this is the call that was asked about.
     */
    public function asked(ToolCall $call): bool
    {
        return hash_equals($this->fingerprint, self::fingerprintOf($call));
    }

    /**
     * The same before and after a call is stored and read back.
     */
    private static function fingerprintOf(ToolCall $call): string
    {
        return hash('sha256', json_encode(
            [$call->ability, $call->arguments],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE,
        ));
    }
}
