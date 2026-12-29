<?php

declare(strict_types=1);

/*
 * A second PHP process for the races of approvals.
 *
 *     php approval-worker.php resume <run> <signal> <agent> <log>   carries an approved run
 *     php approval-worker.php approve <request> <signal> <user>     approves a call
 *     php approval-worker.php refuse <request> <signal> <user>      refuses it
 */

use Pollora\Adi\Domain\Exception\ApprovalException;

require __DIR__.'/bootstrap.php';
require __DIR__.'/approval.php';

[, $mode, $subject, $signal] = $argv;
$won = false;
$errors = [];

echo "ready\n";

for ($i = 0; $i < 60_000 && ! file_exists($signal); $i++) {
    usleep(1000);
}

try {
    match ($mode) {
        'resume' => approvalExecution($argv[4], $argv[5])->execute($subject),
        'approve' => approvalDecisions()->approve($subject, (int) $argv[4]),
        'refuse' => approvalDecisions()->refuse($subject, (int) $argv[4]),
    };
    $won = true;
} catch (ApprovalException) {
    // Somebody else decided first.
} catch (Throwable $error) {
    $errors[] = $error->getMessage();
}

echo json_encode(['won' => $won, 'errors' => $errors]);
