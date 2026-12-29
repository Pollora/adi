<?php

declare(strict_types=1);

use Pollora\Adi\Domain\Exception\ApprovalException;
use Pollora\Adi\Domain\Run\RunStatus;
use Pollora\Adi\Infrastructure\WordPress\AgentAccount;
use Pollora\Adi\Infrastructure\WordPress\Capabilities;
use Pollora\Adi\Infrastructure\WordPress\LedgerSchema;
use Pollora\Adi\Infrastructure\WordPress\RunSchema;
use Pollora\Adi\Infrastructure\WordPress\WpdbApprovalStore;
use Pollora\Adi\Infrastructure\WordPress\WpdbRunStore;

require_once __DIR__.'/run.php';
require_once __DIR__.'/approval.php';

/**
 * Start the processes together and give what each answered.
 *
 * @param  list<list<string>>  $commands  Arguments of the worker, without the signal.
 * @return list<array{won: bool, errors: list<string>}>
 */
function approvalRace(array $commands): array
{
    $signal = tempnam(sys_get_temp_dir(), 'adi');
    unlink($signal);
    $processes = [];

    foreach ($commands as $command) {
        [$mode, $subject] = $command;
        $rest = array_slice($command, 2);
        $process = proc_open([PHP_BINARY, __DIR__.'/approval-worker.php', $mode, $subject, $signal, ...$rest], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $processes[] = [$process, $pipes];
    }

    foreach ($processes as [, $pipes]) {
        fgets($pipes[1]);
    }

    touch($signal);

    $answers = [];

    foreach ($processes as [$process, $pipes]) {
        $answers[] = json_decode((string) stream_get_contents($pipes[1]), true) ?? ['won' => false, 'errors' => [(string) stream_get_contents($pipes[2])]];
        proc_close($process);
    }

    unlink($signal);

    return $answers;
}

beforeEach(function (): void {
    global $wpdb;

    (new RunSchema($wpdb))->install();
    (new LedgerSchema($wpdb))->install();
    (new Capabilities)->install();

    $this->agent = 'it-'.bin2hex(random_bytes(6));
    $this->log = (string) tempnam(sys_get_temp_dir(), 'adi');
    $this->runs = new WpdbRunStore($wpdb);
    $this->approvals = new WpdbApprovalStore($wpdb);
    $this->person = 1;

    $queued = integrationRun($this->agent);
    $this->runs->add($queued);
    approvalExecution($this->agent, $this->log)->execute($queued->id);
    $this->run = $queued->id;
    [$this->request] = $this->approvals->forRun($queued->id);
});

afterEach(function (): void {
    unlink($this->log);
});

it('keeps the request, then the decision, and carries the run to its end', function (): void {
    expect($this->runs->find($this->run)?->status)->toBe(RunStatus::AwaitingApproval)
        ->and($this->request->arguments['title'])->toBe('Crème / "brûlée"')
        ->and($this->request->approved)->toBeNull()
        ->and(array_column(array_map(static fn ($one): array => ['id' => $one->id], $this->approvals->pending(1000)), 'id'))->toContain($this->request->id)
        ->and($this->approvals->settled(new DateTimeImmutable('+1 minute'), 1000))->not->toContain($this->run);

    approvalDecisions()->approve($this->request->id, $this->person, "Vu \xE2\x9C\x93 — \xB1");

    expect($this->approvals->settled(new DateTimeImmutable('+1 minute'), 1000))->toContain($this->run);

    // Read back from the database: the call is still the one approved.
    approvalExecution($this->agent, $this->log)->execute($this->run);
    $kept = $this->approvals->find($this->request->id);

    expect($this->runs->find($this->run)?->reason)->toBeNull()
        ->and($this->runs->find($this->run)?->status)->toBe(RunStatus::Completed)
        ->and(file_get_contents($this->log))->toBe("ran\n")
        ->and($this->approvals->forRun($this->run))->toHaveCount(1)
        ->and($kept?->approved)->toBeTrue()
        ->and($kept?->decidedBy)->toBe($this->person)
        ->and($kept?->editorialOwner)->toBe($this->person)
        ->and($kept?->comment)->toStartWith('Vu ✓');
});

it('takes no decision from an agent account', function (): void {
    $agentUser = (new AgentAccount)->id($this->agent);

    expect(fn () => approvalDecisions()->approve($this->request->id, $agentUser))->toThrow(ApprovalException::class)
        ->and($this->approvals->find($this->request->id)?->approved)->toBeNull();
});

it('runs an approved call once, however many processes carry the run', function (): void {
    approvalDecisions()->approve($this->request->id, $this->person);

    $answers = approvalRace(array_fill(0, 6, ['resume', $this->run, $this->agent, $this->log]));

    expect(array_merge(...array_column($answers, 'errors')))->toBe([])
        ->and(file_get_contents($this->log))->toBe("ran\n")
        ->and($this->runs->find($this->run)?->status)->toBe(RunStatus::Completed);
});

it('lets one decision win when several arrive at once', function (): void {
    $user = (string) $this->person;
    $answers = approvalRace([
        ['approve', $this->request->id, $user],
        ['refuse', $this->request->id, $user],
        ['approve', $this->request->id, $user],
        ['refuse', $this->request->id, $user],
    ]);
    $approved = $this->approvals->find($this->request->id)?->approved;

    expect(array_merge(...array_column($answers, 'errors')))->toBe([])
        ->and(array_filter(array_column($answers, 'won')))->toHaveCount(1)
        ->and($this->runs->find($this->run)?->status)->toBe($approved === true ? RunStatus::AwaitingApproval : RunStatus::Cancelled);
});
