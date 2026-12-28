<?php

declare(strict_types=1);

use Pollora\Adi\Domain\Run\RunStatus;
use Pollora\Adi\Infrastructure\WordPress\RunSchema;
use Pollora\Adi\Infrastructure\WordPress\WpdbKillSwitch;
use Pollora\Adi\Infrastructure\WordPress\WpdbRunStore;

require_once __DIR__.'/run.php';

beforeEach(function (): void {
    global $wpdb;

    (new RunSchema($wpdb))->install();
    $this->switch = new WpdbKillSwitch($wpdb);
    $this->agent = 'it-'.bin2hex(random_bytes(6));
});

afterEach(function (): void {
    $this->switch->resume();
    $this->switch->resume($this->agent);
});

it('stops one agent or all of them, however often it is asked', function (): void {
    expect($this->switch->stops($this->agent))->toBeFalse();

    $this->switch->stop($this->agent);
    $this->switch->stop($this->agent);

    expect($this->switch->stops($this->agent))->toBeTrue()
        ->and($this->switch->stops('another'))->toBeFalse();

    $this->switch->stop();
    $this->switch->resume($this->agent);

    expect($this->switch->stops($this->agent))->toBeTrue()
        ->and($this->switch->stops('another'))->toBeTrue();

    $this->switch->resume();

    expect($this->switch->stops($this->agent))->toBeFalse();
});

it('sees a stop another process wrote, whatever options it had read', function (): void {
    global $wpdb;

    // As a long worker would: its options are in memory before the stop.
    wp_load_alloptions();
    get_option('adi_stop:'.$this->agent);

    $wpdb->insert($wpdb->options, ['option_name' => 'adi_stop:'.$this->agent, 'option_value' => '1', 'autoload' => 'off']);

    expect($this->switch->stops($this->agent))->toBeTrue();
});

it('finds the waiting runs of one agent or of all', function (): void {
    global $wpdb;

    $runs = new WpdbRunStore($wpdb);
    $wpdb->query($wpdb->prepare('TRUNCATE TABLE %i', (new RunSchema($wpdb))->runs()));
    $mine = integrationRun($this->agent);
    $theirs = integrationRun($this->agent.'-other');
    $runs->add($mine);
    $runs->add($theirs);

    expect($runs->waiting($this->agent, 10))->toBe([$mine->id])
        ->and($runs->waiting(null, 10))->toHaveCount(2);

    $running = $runs->update($mine->become(RunStatus::Running, new DateTimeImmutable));

    expect($runs->waiting($this->agent, 10))->toBe([]);

    $runs->update($running->become(RunStatus::AwaitingApproval, new DateTimeImmutable));

    expect($runs->waiting($this->agent, 10))->toBe([$mine->id]);
});
