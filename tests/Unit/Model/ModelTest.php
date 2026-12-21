<?php

declare(strict_types=1);

use Pollora\Adi\Domain\Exception\BudgetExceededException;
use Pollora\Adi\Domain\Exception\InvalidTokenUsageException;
use Pollora\Adi\Domain\Exception\ModelCallException;
use Pollora\Adi\Domain\Model\Message;
use Pollora\Adi\Domain\Model\MessageRole;
use Pollora\Adi\Domain\Model\ModelPrice;
use Pollora\Adi\Domain\Model\ModelRef;
use Pollora\Adi\Domain\Model\ModelResponse;
use Pollora\Adi\Domain\Model\TokenUsage;
use Pollora\Adi\Domain\Money;
use Pollora\Adi\Domain\Tool\ToolCall;
use Pollora\Adi\Domain\Tool\ToolResult;

it('computes the cost of a call', function (TokenUsage $usage, int $micros): void {
    $price = new ModelPrice(Money::of(3), Money::of(15), Money::of(0.3));

    expect($price->costOf($usage)->micros)->toBe($micros);
})->with([
    'nothing' => [fn (): TokenUsage => new TokenUsage(0, 0), 0],
    'input and output' => [fn (): TokenUsage => new TokenUsage(1000, 100), 4500],
    'part of the input cached' => [fn (): TokenUsage => new TokenUsage(1000, 100, 900), 2070],
    'rounded up' => [fn (): TokenUsage => new TokenUsage(1, 0, 1), 1],
]);

it('charges cached input at the full price when no other is known', function (): void {
    $price = new ModelPrice(Money::of(3), Money::of(15));

    expect($price->costOf(new TokenUsage(1000, 0, 1000))->micros)->toBe(3000);
});

it('refuses inconsistent token usage', function (int $input, int $output, ?int $cached): void {
    expect(fn (): TokenUsage => new TokenUsage($input, $output, $cached))->toThrow(InvalidTokenUsageException::class);
})->with([[-1, 0, null], [0, -1, null], [10, 0, 11], [10, 0, -1]]);

it('knows whether the model wants tools', function (ModelResponse $response, bool $wants): void {
    expect($response->wantsTools())->toBe($wants);
})->with([
    [fn (): ModelResponse => new ModelResponse(new ModelRef('acme', 'one'), 'Done.', new TokenUsage(1, 1)), false],
    [fn (): ModelResponse => new ModelResponse(new ModelRef('acme', 'one'), '', new TokenUsage(1, 1), [new ToolCall('1', 'a/b')]), true],
]);

it('says who a message comes from', function (Message $message, MessageRole $role): void {
    expect($message->role)->toBe($role);
})->with([
    [fn (): Message => Message::user('Hello'), MessageRole::User],
    [fn (): Message => Message::model('Hi', new ToolCall('1', 'a/b')), MessageRole::Model],
    [fn (): Message => Message::toolResults(ToolResult::success(new ToolCall('1', 'a/b'), 1)), MessageRole::Tool],
]);

it('says whether a failed call is worth another try', function (ModelCallException $exception, bool $retryable): void {
    expect([$exception->retryable, $exception->getMessage()])->toBe([$retryable, 'Call to acme/one failed: Nope.']);
})->with([
    [fn (): ModelCallException => ModelCallException::temporary(new ModelRef('acme', 'one'), 'Nope.'), true],
    [fn (): ModelCallException => ModelCallException::permanent(new ModelRef('acme', 'one'), 'Nope.'), false],
]);

it('says how much was missing when a budget is exceeded', function (): void {
    expect(BudgetExceededException::for('run-1', Money::micros(10), Money::micros(4))->getMessage())
        ->toBe('Run "run-1" needs 10 micros and 4 are left.');
});
