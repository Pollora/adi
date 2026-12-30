<?php

declare(strict_types=1);

/*
 * A second PHP process that undoes a run.
 *
 *     php undo-worker.php <run> <signal> <user>        waits for the signal, then undoes
 *     php undo-worker.php <run> <signal> <user> die    stops dead after the first restore
 */

use Pollora\Adi\Domain\Exception\ChangesetException;

require __DIR__.'/bootstrap.php';
require __DIR__.'/undo.php';

[, $runId, $signal, $person] = $argv;
$won = false;
$errors = [];

echo "ready\n";

for ($i = 0; $i < 60_000 && ! file_exists($signal); $i++) {
    usleep(1000);
}

try {
    $won = undoRun($argv[4] ?? null)->undo($runId, (int) $person)->restored > 0;
} catch (ChangesetException) {
    // The other process holds the run, or has undone it.
} catch (Throwable $error) {
    $errors[] = $error->getMessage();
}

echo json_encode(['won' => $won, 'errors' => $errors]);
