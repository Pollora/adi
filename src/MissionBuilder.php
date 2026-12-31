<?php

declare(strict_types=1);

namespace Pollora\Adi;

use Closure;
use Pollora\Adi\Domain\Exception\InvalidMissionException;
use Pollora\Adi\Domain\Mission\MissionDefinition;
use Pollora\Adi\Domain\Mission\MissionStep;
use Pollora\Adi\Domain\Mission\StepKind;

/**
 * Describes a mission step by step:
 *
 *     Adi::mission('monthly-report')
 *         ->step('research', 'researcher')
 *         ->step('write', 'writer', after: ['research'], task: fn (array $results) => ['notes' => $results['research']])
 *         ->checkpoint('review', 'Publish this report?', after: ['write']);
 */
final class MissionBuilder
{
    private string $label = '';

    /** @var list<MissionStep> */
    private array $steps = [];

    public function __construct(private readonly string $id) {}

    public function label(string $label): self
    {
        $this->label = $label;

        return $this;
    }

    /**
     * @param  list<string>  $after
     * @param  (Closure(array<string, mixed>): array<array-key, mixed>)|null  $task  See MissionStep. Without it
     *                                                                               the agent is given the results
     *                                                                               of the steps it waits for.
     */
    public function step(string $id, string $agent, array $after = [], ?Closure $task = null, string $label = ''): self
    {
        $this->steps[] = new MissionStep($id, StepKind::Agent, $label === '' ? $id : $label, $agent, $after, $task);

        return $this;
    }

    /**
     * Stop until a person says to go on.
     *
     * @param  list<string>  $after
     */
    public function checkpoint(string $id, string $question, array $after = [], string $label = ''): self
    {
        $this->steps[] = new MissionStep($id, StepKind::Checkpoint, $label === '' ? $id : $label, after: $after, question: $question);

        return $this;
    }

    /**
     * @throws InvalidMissionException
     */
    public function build(): MissionDefinition
    {
        return new MissionDefinition($this->id, $this->label === '' ? $this->id : $this->label, $this->steps);
    }
}
