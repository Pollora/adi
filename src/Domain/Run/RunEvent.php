<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Run;

use DateTimeImmutable;

/**
 * A fact about a run, for the journal and for whoever listens.
 */
final readonly class RunEvent
{
    /**
     * The details that say what happened without saying what was handled. Listed
     * rather than excluded, so that a detail added later is content until said otherwise.
     */
    private const array METADATA = [
        'status', 'position', 'index', 'ability', 'approval', 'approved', 'by', 'provider', 'model',
        'input_tokens', 'output_tokens', 'cost', 'reserved', 'thrown_at', 'failed', 'edited',
    ];

    /**
     * @param  array<string, mixed>  $details
     */
    public function __construct(
        public string $runId,
        public RunEventType $type,
        public DateTimeImmutable $at,
        public array $details = [],
    ) {}

    /**
     * The same fact without its content. An error keeps only that there was one:
     * its words may repeat what the run handled.
     */
    public function withoutContent(): self
    {
        $details = array_intersect_key($this->details, array_flip(self::METADATA));

        if (isset($this->details['error'])) {
            $details['failed'] = true;
        }

        return new self($this->runId, $this->type, $this->at, $details);
    }
}
