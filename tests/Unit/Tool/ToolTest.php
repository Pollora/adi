<?php

declare(strict_types=1);

use Pollora\Adi\Domain\Tool\ToolCall;
use Pollora\Adi\Domain\Tool\ToolEffect;
use Pollora\Adi\Domain\Tool\ToolResult;

it('reads the effect of an ability from its annotations', function (?bool $readonly, ?bool $destructive, ToolEffect $effect): void {
    expect(ToolEffect::fromAnnotations($readonly, $destructive))->toBe($effect);
})->with([
    'read' => [true, false, ToolEffect::Reads],
    'read, rest unknown' => [true, null, ToolEffect::Reads],
    'write' => [false, false, ToolEffect::Writes],
    'destructive' => [false, true, ToolEffect::Destructive],
    'contradictory' => [true, true, ToolEffect::Destructive],
    'write, rest unknown' => [false, null, ToolEffect::Unknown],
    'not destructive, rest unknown' => [null, false, ToolEffect::Unknown],
    'nothing declared' => [null, null, ToolEffect::Unknown],
]);

it('carries the id of the call in its result', function (): void {
    $result = ToolResult::success(new ToolCall('call-1', 'core/read-content'), ['title' => 'Hello']);

    expect([$result->callId, $result->content, $result->failed()])->toBe(['call-1', ['title' => 'Hello'], false]);
});

it('gives the model the reason of a failure', function (): void {
    $result = ToolResult::failure(new ToolCall('call-1', 'core/read-content'), 'Not allowed.');

    expect([$result->error, $result->failed()])->toBe(['Not allowed.', true]);
});
