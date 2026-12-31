<?php

declare(strict_types=1);

/*
 * A second PHP process that drives a mission.
 *
 *     php mission-worker.php <mission> <signal>        waits for the signal, then drives
 *     php mission-worker.php <mission> <signal> die    is killed as it queues a run
 */

require __DIR__.'/bootstrap.php';
require __DIR__.'/mission.php';

[, $mission, $signal] = $argv;

global $wpdb;

$site = new MissionSite($wpdb);
$site->declare();
$site->exits = ($argv[3] ?? '') === 'die';

echo "ready\n";

for ($i = 0; $i < 60_000 && ! file_exists($signal); $i++) {
    usleep(1000);
}

$site->workflow->drive($mission);
