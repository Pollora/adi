<?php

declare(strict_types=1);

namespace Pollora\Adi\Infrastructure\Evaluation;

use NeuronAI\Evaluation\AssertionResult;
use NeuronAI\Evaluation\Assertions\IsValidJson;
use NeuronAI\Evaluation\Assertions\MatchesRegex;
use NeuronAI\Evaluation\Assertions\StringContainsAll;
use NeuronAI\Evaluation\Assertions\StringLengthBetween;
use Pollora\Adi\Domain\Evaluation\CheckResult;
use Pollora\Adi\Domain\Evaluation\Expectation;
use Pollora\Adi\Domain\Evaluation\ExpectationType;
use Pollora\Adi\Domain\Evaluation\Outcome;
use Pollora\Adi\Domain\Port\AnswerChecker;

/**
 * Checks text with the assertions of Neuron's evaluation module; what is about the
 * proposed writes, or a rule of the site, is checked here.
 */
final readonly class NeuronAnswerChecker implements AnswerChecker
{
    /**
     * {@inheritDoc}
     */
    public function check(Expectation $expectation, Outcome $outcome): CheckResult
    {
        $result = match ($expectation->type) {
            ExpectationType::Keywords => (new StringContainsAll($expectation->keywords))->evaluate($outcome->answer),
            ExpectationType::Pattern => (new MatchesRegex($expectation->text))->evaluate($outcome->answer),
            ExpectationType::Length => (new StringLengthBetween($expectation->min, $expectation->max))->evaluate($outcome->answer),
            ExpectationType::Json => (new IsValidJson)->evaluate($outcome->answer),
            default => null,
        };

        if ($result instanceof AssertionResult) {
            return new CheckResult($expectation->label, $result->passed, $result->score);
        }

        return CheckResult::of($expectation->label, match (true) {
            $expectation->type === ExpectationType::Proposes => in_array($expectation->text, array_column($outcome->proposed, 'ability'), true),
            $expectation->type === ExpectationType::Rule && $expectation->rule instanceof \Closure => ($expectation->rule)($outcome),
            // A judged expectation needs a model: it is never passed here.
            default => false,
        });
    }
}
