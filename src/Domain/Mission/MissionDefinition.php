<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Mission;

use Pollora\Adi\Domain\Exception\InvalidMissionException;

/**
 * Steps carried out by several agents, in the order their dependencies allow.
 */
final readonly class MissionDefinition
{
    private const string NAME = '/^[a-z0-9]+(-[a-z0-9]+)*\z/';

    /**
     * @param  list<MissionStep>  $steps  A step only waits for steps listed before it, so none waits for itself.
     *
     * @throws InvalidMissionException
     */
    public function __construct(public string $id, public string $label, public array $steps)
    {
        if (preg_match(self::NAME, $id) !== 1 || strlen($id) > 64) {
            throw InvalidMissionException::badId($id);
        }

        if ($steps === []) {
            throw InvalidMissionException::noSteps($id);
        }

        $known = [];

        foreach ($steps as $step) {
            if (preg_match(self::NAME, $step->id) !== 1 || strlen($step->id) > 64 || in_array($step->id, $known, true)) {
                throw InvalidMissionException::badStep($id, $step->id);
            }

            if (array_diff($step->after, $known) !== []) {
                throw InvalidMissionException::unknownDependency($id, $step->id);
            }

            if ($step->kind === StepKind::Agent && $step->agent === '') {
                throw InvalidMissionException::badStep($id, $step->id);
            }

            $known[] = $step->id;
        }
    }

    public function step(string $id): ?MissionStep
    {
        foreach ($this->steps as $step) {
            if ($step->id === $id) {
                return $step;
            }
        }

        return null;
    }
}
