<?php

declare(strict_types=1);

use Pollora\Adi\Domain\Agent\Trigger;
use Pollora\Adi\Domain\Exception\InvalidRunInputException;
use Pollora\Adi\Domain\Run\IdempotencyKey;

it('is the same for the same work', function (): void {
    $first = IdempotencyKey::for('seo-writer', Trigger::action('save_post'), 'post:42', ['a' => 1, 'b' => ['x' => 1, 'y' => 2]]);
    $second = IdempotencyKey::for('seo-writer', Trigger::action('save_post'), 'post:42', ['b' => ['y' => 2, 'x' => 1], 'a' => 1]);

    expect($first->equals($second))->toBeTrue();
});

it('differs when any part of the work differs', function (IdempotencyKey $other): void {
    $key = IdempotencyKey::for('seo-writer', Trigger::action('save_post'), 'post:42', ['tags' => ['a', 'b']]);

    expect($key->equals($other))->toBeFalse();
})->with([
    'agent' => fn (): IdempotencyKey => IdempotencyKey::for('translator', Trigger::action('save_post'), 'post:42', ['tags' => ['a', 'b']]),
    'trigger name' => fn (): IdempotencyKey => IdempotencyKey::for('seo-writer', Trigger::action('edit_post'), 'post:42', ['tags' => ['a', 'b']]),
    'trigger type' => fn (): IdempotencyKey => IdempotencyKey::for('seo-writer', Trigger::command('save_post'), 'post:42', ['tags' => ['a', 'b']]),
    'object' => fn (): IdempotencyKey => IdempotencyKey::for('seo-writer', Trigger::action('save_post'), 'post:43', ['tags' => ['a', 'b']]),
    'inputs' => fn (): IdempotencyKey => IdempotencyKey::for('seo-writer', Trigger::action('save_post'), 'post:42', ['tags' => ['a', 'c']]),
    'order of a list' => fn (): IdempotencyKey => IdempotencyKey::for('seo-writer', Trigger::action('save_post'), 'post:42', ['tags' => ['b', 'a']]),
    'occurrence' => fn (): IdempotencyKey => IdempotencyKey::for('seo-writer', Trigger::action('save_post'), 'post:42', ['tags' => ['a', 'b']], '2026-12-21'),
]);

it('refuses inputs that cannot be written as JSON', function (): void {
    expect(fn (): IdempotencyKey => IdempotencyKey::for('seo-writer', Trigger::manual(), inputs: ['bad' => "\xB1\x31"]))
        ->toThrow(InvalidRunInputException::class, 'seo-writer');
});

it('refuses to read back something that is not a key', function (string $value): void {
    expect(fn (): IdempotencyKey => IdempotencyKey::fromString($value))->toThrow(InvalidRunInputException::class);
})->with([[''], ['abc'], [str_repeat('a', 64)."\n"]]);
