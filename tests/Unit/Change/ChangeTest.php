<?php

declare(strict_types=1);

use Pollora\Adi\Domain\Change\Change;

it('gives a state the same fingerprint whatever the order of its keys', function (): void {
    expect(Change::fingerprint(['title' => 'A', 'meta' => ['b' => 2, 'a' => 1]]))
        ->toBe(Change::fingerprint(['meta' => ['a' => 1, 'b' => 2], 'title' => 'A']));
});

it('tells apart states that differ, the order of a list and an object that is not there', function (): void {
    $of = Change::fingerprint(...);

    expect($of(['title' => 'A']))->not->toBe($of(['title' => 'B']))
        ->and($of(['items' => [1, 2]]))->not->toBe($of(['items' => [2, 1]]))
        ->and($of(null))->not->toBe($of([]));
});
