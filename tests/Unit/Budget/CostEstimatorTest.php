<?php

declare(strict_types=1);

use Pollora\Adi\Domain\Budget\CostEstimator;
use Pollora\Adi\Domain\Exception\UnpricedModelException;
use Pollora\Adi\Domain\Model\Message;
use Pollora\Adi\Domain\Model\ModelRef;
use Pollora\Adi\Domain\Model\ModelRequest;
use Pollora\Adi\Domain\Tool\ToolCall;
use Pollora\Adi\Domain\Tool\ToolDefinition;
use Pollora\Adi\Domain\Tool\ToolResult;
use Pollora\Adi\Infrastructure\Pricing\ConfiguredPricingSource;

function estimateRequest(string $instructions = '', int $maxOutputTokens = 1000): ModelRequest
{
    return new ModelRequest(new ModelRef('acme', 'large'), $instructions, [], $maxOutputTokens, 30);
}

beforeEach(function (): void {
    $this->estimator = new CostEstimator(new ConfiguredPricingSource(['acme/large' => ['input' => 2, 'output' => 10]]));
});

it('counts the answer as long as allowed, and the prompt at two bytes a token', function (): void {
    $empty = $this->estimator->estimate(estimateRequest())->micros;
    $long = $this->estimator->estimate(estimateRequest(str_repeat('a', 2000)))->micros;

    expect($empty)->toBeGreaterThanOrEqual(10_000)->toBeLessThan(10_200)
        // 1000 more input tokens at 2 per million.
        ->and($long - $empty)->toBe(2000);
});

it('refuses a model without a price', function (): void {
    $estimator = new CostEstimator(new ConfiguredPricingSource([]));

    expect(fn () => $estimator->estimate(estimateRequest()))->toThrow(UnpricedModelException::class, 'acme/large');
});

it('counts the messages, the tool calls, their results and the tools offered', function (): void {
    $cost = fn (array $messages, array $tools = []): int => $this->estimator
        ->estimate(new ModelRequest(new ModelRef('acme', 'large'), '', $messages, 0, 30, $tools))
        ->micros;
    $call = new ToolCall('1', 'site/read', ['id' => str_repeat('a', 100)]);
    $messages = [Message::user(str_repeat('a', 100))];
    $costs = [$cost([]), $cost($messages)];
    $messages[] = Message::model('', $call);
    $costs[] = $cost($messages);
    $messages[] = Message::toolResults(ToolResult::success($call, str_repeat('a', 100)));
    $costs[] = $cost($messages);
    $costs[] = $cost($messages, [new ToolDefinition('site/read', str_repeat('a', 100))]);

    foreach (range(1, 4) as $step) {
        // At least the 100 bytes added, at 2 micros for 2 bytes.
        expect($costs[$step] - $costs[$step - 1])->toBeGreaterThanOrEqual(100);
    }
});

it('refuses a request it cannot measure rather than count it as empty', function (): void {
    $call = new ToolCall('1', 'site/read');
    $request = new ModelRequest(new ModelRef('acme', 'large'), '', [Message::toolResults(ToolResult::success($call, NAN))], 10, 30);

    expect(fn () => $this->estimator->estimate($request))->toThrow(JsonException::class);
});
