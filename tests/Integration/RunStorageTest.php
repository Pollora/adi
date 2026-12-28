<?php

declare(strict_types=1);

use Pollora\Adi\Domain\Agent\Trigger;
use Pollora\Adi\Domain\Exception\RunStoreException;
use Pollora\Adi\Domain\Model\Message;
use Pollora\Adi\Domain\Model\ModelRef;
use Pollora\Adi\Domain\Money;
use Pollora\Adi\Domain\Run\IdempotencyKey;
use Pollora\Adi\Domain\Run\Run;
use Pollora\Adi\Domain\Run\RunEvent;
use Pollora\Adi\Domain\Run\RunEventType;
use Pollora\Adi\Domain\Run\RunStatus;
use Pollora\Adi\Domain\Tool\ToolCall;
use Pollora\Adi\Domain\Tool\ToolResult;
use Pollora\Adi\Infrastructure\WordPress\RunSchema;
use Pollora\Adi\Infrastructure\WordPress\WpdbConversationStore;
use Pollora\Adi\Infrastructure\WordPress\WpdbRunJournal;
use Pollora\Adi\Infrastructure\WordPress\WpdbRunStore;

require_once __DIR__.'/run.php';

beforeEach(function (): void {
    global $wpdb;

    (new RunSchema($wpdb))->install();
    $this->runs = new WpdbRunStore($wpdb);
    $this->agent = 'it-'.bin2hex(random_bytes(6));
});

/** A run of its own: no other test holds its idempotency key. */
function storedRun(string $agent, ?int $initiatedBy = null): Run
{
    return Run::queue(
        wp_generate_uuid4(),
        $agent,
        Trigger::action('save_post'),
        IdempotencyKey::for($agent, Trigger::action('save_post'), 'post:1', occurrence: wp_generate_uuid4()),
        new DateTimeImmutable('2026-12-28 10:00:00 UTC'),
        ['title' => 'Crème brûlée 🍮', 'ratio' => 1.0, 'tags' => []],
        $initiatedBy,
    );
}

/**
 * Run the worker in several processes, and release them together.
 *
 * @return list<bool> What each was answered.
 */
function contend(int $processes, string $mode, string ...$subjects): array
{
    $signal = sys_get_temp_dir().'/adi-go-'.wp_generate_uuid4();
    // One subject is shared by every process; several are dealt out, one each.
    $workers = array_map(fn (int $i): array => worker($mode, $subjects[$i % count($subjects)], $signal), range(0, $processes - 1));

    foreach ($workers as [, $output]) {
        expect(fgets($output))->toBe("ready\n");
    }

    touch($signal);

    $answers = array_map(static function (array $worker): bool {
        [$process, $output] = $worker;
        $report = json_decode((string) stream_get_contents($output), true);
        proc_close($process);

        expect($report['errors'])->toBe([]);

        return $report['won'];
    }, $workers);

    unlink($signal);

    return $answers;
}

it('reads a run back as it was stored', function (): void {
    $run = storedRun($this->agent);

    expect($this->runs->add($run))->toBeTrue()
        ->and($this->runs->find($run->id))->toEqual($run)
        ->and($this->runs->find(wp_generate_uuid4()))->toBeNull();
});

it('keeps nobody apart from the visitor who is not logged in', function (?int $initiatedBy): void {
    $run = storedRun($this->agent, $initiatedBy);
    $this->runs->add($run);

    expect($this->runs->find($run->id)?->initiatedBy)->toBe($initiatedBy);
})->with([null, 0, 7]);

it('stores one run when processes add the same work at once', function (): void {
    global $wpdb;

    expect(array_filter(contend(8, 'add', $this->agent)))->toHaveCount(1)
        ->and((int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE agent_id = %s', (new RunSchema($wpdb))->runs(), $this->agent)))->toBe(1);
});

it('lets one process only take a queued run', function (): void {
    $run = storedRun($this->agent);
    $this->runs->add($run);

    expect(array_filter(contend(8, 'claim', $run->id)))->toHaveCount(1)
        ->and($this->runs->find($run->id)?->status)->toBe(RunStatus::Running);
});

it('lets no more runs of an agent start at once than its limit', function (): void {
    global $wpdb;

    $ids = array_map(function (): string {
        $run = storedRun($this->agent);
        $this->runs->add($run);

        return $run->id;
    }, range(1, 8));

    expect(array_filter(contend(8, 'take', ...$ids)))->toHaveCount(2)
        ->and((int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE agent_id = %s AND status = %s', (new RunSchema($wpdb))->runs(), $this->agent, RunStatus::Running->value)))->toBe(2);
});

it('refuses a writer who read an older version of the run', function (): void {
    $queued = storedRun($this->agent);
    $this->runs->add($queued);
    $at = new DateTimeImmutable('2026-12-28 10:00:05 UTC');
    $running = $this->runs->update($queued->become(RunStatus::Running, $at));

    // A worker and an administrator hold the same running run; the worker writes first.
    $seenByAdministrator = $this->runs->find($queued->id);
    $stepped = $this->runs->update($running->step(Money::of(0.25), $at));

    expect($stepped)->not->toBeNull()
        ->and($this->runs->update($seenByAdministrator->become(RunStatus::Cancelled, $at)))->toBeNull();

    // Read again, the cancellation passes and the cost stays; the worker can no longer complete the run.
    $cancelled = $this->runs->update($this->runs->find($queued->id)->become(RunStatus::Cancelled, $at, 'Stopped by an administrator.'));

    expect($this->runs->update($stepped->become(RunStatus::Completed, $at)))->toBeNull()
        ->and($this->runs->find($queued->id))->toEqual($cancelled)
        ->status->toBe(RunStatus::Cancelled)
        ->reason->toBe('Stopped by an administrator.')
        ->steps->toBe(1)
        ->cost->micros->toBe(250_000);
});

it('writes a run that changes nothing but its version', function (): void {
    $queued = storedRun($this->agent);
    $this->runs->add($queued);
    $running = $this->runs->update($queued->become(RunStatus::Running, new DateTimeImmutable('2026-12-28 10:00:05 UTC')));

    expect($this->runs->update($running))->not->toBeNull();
});

it('ends a run whatever its reason holds', function (string $reason, string $kept): void {
    $queued = storedRun($this->agent);
    $this->runs->add($queued);
    $failed = $queued->become(RunStatus::Failed, new DateTimeImmutable, $reason);

    expect($this->runs->update($failed))->not->toBeNull()
        ->and($this->runs->find($queued->id)?->reason)->toBe($kept);
})->with([
    'bytes that are not UTF-8' => ["bad \xC3 byte", "bad \u{FFFD} byte"],
    'more than its column holds' => [str_repeat('é', 40_000), str_repeat('é', 2000)],
    'characters of four bytes' => ['🍮 failed', '🍮 failed'],
]);

it('does not take a database failure for a duplicate', function (): void {
    global $wpdb;

    $run = storedRun($this->agent);
    $prefix = $wpdb->prefix;
    $wpdb->prefix = 'gone_';
    $shown = $wpdb->suppress_errors(true);

    try {
        expect(fn () => $this->runs->add($run))->toThrow(RunStoreException::class);
    } finally {
        $wpdb->prefix = $prefix;
        $wpdb->suppress_errors($shown);
    }
});

it('reads the journal of a run in the order it was written', function (): void {
    global $wpdb;

    $journal = new WpdbRunJournal($wpdb);
    $id = wp_generate_uuid4();
    $at = new DateTimeImmutable('2026-12-28 10:00:00 UTC');
    $events = [
        new RunEvent($id, RunEventType::ModelCalled, $at, ['cost' => 1200]),
        new RunEvent($id, RunEventType::ToolCalled, $at, ['ability' => 'core/get-site-info', 'arguments' => []]),
    ];
    array_map($journal->record(...), $events);

    expect($journal->of($id))->toEqual($events);
});

it('gives a conversation back with what the provider needs to carry it on', function (): void {
    global $wpdb;

    $conversations = new WpdbConversationStore($wpdb);
    $id = wp_generate_uuid4();
    $call = new ToolCall('call_1', 'core/get-site-info', ['fields' => ['name']]);
    $messages = [
        Message::user('Quel est le nom du site ?'),
        Message::model('', $call)->withProviderState(new ModelRef('anthropic', 'claude-x'), ['role' => 'model', 'parts' => [['signature' => 'abc=', 'score' => 1.0]]]),
        Message::toolResults(ToolResult::success($call, ['name' => 'Démo']), ToolResult::failure($call, 'Not allowed.')),
        Message::model('Le site s’appelle Démo.'),
    ];

    foreach ($messages as $position => $message) {
        $conversations->append($id, $position, $message);
    }

    expect($conversations->of($id))->toEqual($messages);
});

it('writes a place of a conversation once', function (): void {
    global $wpdb;

    $conversations = new WpdbConversationStore($wpdb);
    $id = wp_generate_uuid4();
    $conversations->append($id, 0, Message::user('first'));
    $shown = $wpdb->suppress_errors(true);

    try {
        expect(fn () => $conversations->append($id, 0, Message::user('second')))->toThrow(RunStoreException::class);
    } finally {
        $wpdb->suppress_errors($shown);
    }

    expect($conversations->of($id))->toEqual([Message::user('first')]);
});
