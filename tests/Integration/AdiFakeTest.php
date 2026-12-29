<?php

declare(strict_types=1);

use Pollora\Adi\Adi;
use Pollora\Adi\AgentRegistry;
use Pollora\Adi\Domain\Run\RunStatus;
use Pollora\Adi\Domain\Tool\ToolEffect;
use Pollora\Adi\Testing\FakeResponse;

afterEach(function (): void {
    Adi::useRegistry(null);
});

it('describes a registered ability by its own annotations, and does not run it', function (): void {
    Adi::useRegistry(new AgentRegistry);
    Adi::agent('describer')->instructions('Describe the site.')->uses('core/get-site-info');
    Adi::fake([FakeResponse::toolCall('core/get-site-info'), FakeResponse::text('Done.')])
        // What the test says does not stand against what the site says: it only reads.
        ->ability('core/get-site-info', ToolEffect::Destructive, 'from the test');

    $ran = 0;
    $count = static function () use (&$ran): void {
        $ran++;
    };
    add_action('wp_before_execute_ability', $count);

    try {
        $run = Adi::run('describer');
    } finally {
        remove_action('wp_before_execute_ability', $count);
    }

    expect($run->status)->toBe(RunStatus::Completed)
        ->and($ran)->toBe(0);
    Adi::assertAbilityCalled('core/get-site-info');
    Adi::assertNothingWritten();
});
