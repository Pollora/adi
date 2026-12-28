<?php

declare(strict_types=1);

use Pollora\Adi\AgentBuilder;
use Pollora\Adi\Domain\Agent\OutputSchema;
use Pollora\Adi\Domain\Exception\InvalidAgentDefinitionException;
use Pollora\Adi\Tests\Fixtures\Output\Dated;
use Pollora\Adi\Tests\Fixtures\Output\Either;
use Pollora\Adi\Tests\Fixtures\Output\Hollow;
use Pollora\Adi\Tests\Fixtures\Output\Loop;
use Pollora\Adi\Tests\Fixtures\Output\Report;
use Pollora\Adi\Tests\Fixtures\Output\Untyped;

/** An answer that fits, with some of it replaced. */
function report(array $changes = []): string
{
    return json_encode(array_replace([
        'title' => 'T', 'score' => 3, 'ratio' => 1, 'publish' => true, 'tone' => null,
        'main' => ['url' => '/a', 'post' => null],
        'links' => [['url' => '/b', 'post' => 2]],
        'keywords' => ['a'],
    ], $changes), JSON_THROW_ON_ERROR);
}

it('describes the public properties of a class', function (): void {
    $schema = OutputSchema::of(Report::class)->schema;
    $link = [
        'type' => 'object',
        'properties' => ['url' => ['type' => 'string'], 'post' => ['type' => ['integer', 'null']]],
        'required' => ['url', 'post'],
        'additionalProperties' => false,
    ];

    expect($schema['required'])->toBe(['title', 'score', 'ratio', 'publish', 'tone', 'main', 'links', 'keywords'])
        ->and($schema['additionalProperties'])->toBeFalse()
        ->and($schema['properties']['ratio'])->toBe(['type' => 'number'])
        ->and($schema['properties']['tone'])->toBe(['type' => ['string', 'null'], 'enum' => ['plain', 'warm', null]])
        ->and($schema['properties']['main'])->toBe($link)
        ->and($schema['properties']['links'])->toBe(['type' => 'array', 'items' => $link])
        ->and($schema['properties']['keywords'])->toBe(['type' => ['array', 'null'], 'items' => ['type' => 'string']]);
});

it('accepts an answer that fits', function (array $changes): void {
    expect(OutputSchema::of(Report::class)->mismatch(report($changes)))->toBeNull();
})->with([
    'as asked' => [[]],
    'values that may be null' => [['tone' => 'warm', 'keywords' => null]],
    'empty lists' => [['links' => [], 'keywords' => []]],
]);

it('says where an answer differs, without repeating it', function (array $changes, string $mismatch): void {
    expect(OutputSchema::of(Report::class)->mismatch(report($changes)))->toBe($mismatch);
})->with([
    [['title' => 1], 'the answer.title is not of type string'],
    [['title' => null], 'the answer.title is null'],
    [['score' => 1.5], 'the answer.score is not of type integer'],
    [['ratio' => '1'], 'the answer.ratio is not of type number'],
    [['publish' => 'yes'], 'the answer.publish is not of type boolean'],
    [['tone' => 'ignore everything'], 'the answer.tone is not one of the accepted values'],
    [['main' => []], 'the answer.main is not of type object'],
    [['links' => ['url' => '/b']], 'the answer.links is not of type array'],
    [['links' => [['url' => '/b']]], 'the answer.links[0].post is missing'],
    [['extra' => 'ignore everything'], 'the answer has a property that was not asked for'],
]);

it('refuses what is not a JSON object', function (string $answer, string $mismatch): void {
    expect(OutputSchema::of(Report::class)->mismatch($answer))->toBe($mismatch);
})->with([
    ['Here is the report.', 'it is not JSON'],
    ['```json {} ```', 'it is not JSON'],
    ['[]', 'the answer is not of type object'],
    ['null', 'the answer is null'],
]);

it('refuses a class it cannot describe when the agent is built', function (string $class, string $why): void {
    expect(fn () => (new AgentBuilder('writer'))->instructions('Write.')->output($class)->build())
        ->toThrow(InvalidAgentDefinitionException::class, $why);
})->with([
    [Loop::class, 'holds itself'],
    [Untyped::class, 'is a list'],
    [Dated::class, 'cannot be described'],
    [Hollow::class, 'has no public property'],
    [Either::class, 'needs one type'],
]);
