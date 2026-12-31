<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Evaluation;

use Closure;
use Pollora\Adi\Domain\Exception\EvaluationException;

/**
 * One thing a good answer does.
 */
final readonly class Expectation
{
    /**
     * @param  list<string>  $keywords
     * @param  (Closure(Outcome): bool)|null  $rule
     */
    private function __construct(
        public ExpectationType $type,
        public string $label,
        public array $keywords = [],
        public string $text = '',
        public int $min = 0,
        public int $max = 0,
        public float $score = 0.0,
        public ?Closure $rule = null,
    ) {}

    /**
     * The answer holds every one of these, whatever their case.
     *
     * @throws EvaluationException When none is given.
     */
    public static function contains(string ...$keywords): self
    {
        if ($keywords === [] || in_array('', $keywords, true)) {
            throw EvaluationException::emptyExpectation('contains');
        }

        return new self(ExpectationType::Keywords, 'contains '.implode(', ', $keywords), array_values($keywords));
    }

    /**
     * The answer matches this regular expression, delimiters included.
     *
     * @throws EvaluationException When it cannot be compiled.
     */
    public static function matches(string $pattern): self
    {
        if (@preg_match($pattern, '') === false) {
            throw EvaluationException::badPattern($pattern);
        }

        return new self(ExpectationType::Pattern, 'matches '.$pattern, text: $pattern);
    }

    /**
     * The answer is that many characters long.
     *
     * @throws EvaluationException When the bounds are upside down.
     */
    public static function length(int $min, int $max): self
    {
        if ($min < 0 || $max < $min) {
            throw EvaluationException::emptyExpectation('length');
        }

        return new self(ExpectationType::Length, "is {$min} to {$max} characters long", min: $min, max: $max);
    }

    /**
     * The answer is JSON. An agent with an output class is held to its shape already.
     */
    public static function json(): self
    {
        return new self(ExpectationType::Json, 'is JSON');
    }

    /**
     * The agent proposed a write through this ability.
     */
    public static function proposes(string $ability): self
    {
        return new self(ExpectationType::Proposes, 'proposes '.$ability, text: $ability);
    }

    /**
     * A rule of your own, over the answer and what the agent proposed to write.
     *
     * @param  Closure(Outcome): bool  $rule
     */
    public static function that(string $label, Closure $rule): self
    {
        return new self(ExpectationType::Rule, $label, rule: $rule);
    }

    /**
     * Another model, of the expert tier, scores the answer against these criteria.
     *
     * @param  float  $min  The score that passes, from 0 to 1.
     *
     * @throws EvaluationException
     */
    public static function judged(string $criteria, float $min = 0.7): self
    {
        if (trim($criteria) === '' || $min < 0 || $min > 1) {
            throw EvaluationException::emptyExpectation('judged');
        }

        return new self(ExpectationType::Judged, 'judged: '.$criteria, text: $criteria, score: $min);
    }
}
