<?php

declare(strict_types=1);

use Pollora\Adi\Infrastructure\WordPress\LedgerSchema;
use Pollora\Adi\Infrastructure\WordPress\WpdbCallRate;

beforeEach(function (): void {
    global $wpdb;

    (new LedgerSchema($wpdb))->install();
    $wpdb->query($wpdb->prepare('DELETE FROM %i', (new LedgerSchema($wpdb))->rates()));
});

it('counts the calls of a minute, of an agent and of the site, and starts again the next one', function (): void {
    global $wpdb;

    $time = 600_030;
    $rate = new WpdbCallRate($wpdb, perAgent: 2, perSite: 3, now: function () use (&$time): int {
        return $time;
    });

    expect([$rate->take('a'), $rate->take('a')])->toBe([0, 0])
        ->and($rate->take('a'))->toBe(30)
        ->and($rate->take('b'))->toBe(0)
        ->and($rate->take('b'))->toBe(30);

    $time += 30;

    expect($rate->take('a'))->toBe(0);
});
