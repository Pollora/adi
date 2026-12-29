<?php

declare(strict_types=1);

use Pollora\Adi\Domain\Agent\Trigger;
use Pollora\Adi\Domain\Approval\Approval;
use Pollora\Adi\Domain\Exception\RunStoreException;
use Pollora\Adi\Domain\Model\Message;
use Pollora\Adi\Domain\Run\IdempotencyKey;
use Pollora\Adi\Domain\Run\Run;
use Pollora\Adi\Domain\Run\RunEvent;
use Pollora\Adi\Domain\Run\RunEventType;
use Pollora\Adi\Domain\Run\RunStatus;
use Pollora\Adi\Domain\Tool\ToolCall;
use Pollora\Adi\Infrastructure\WordPress\RunSchema;
use Pollora\Adi\Infrastructure\WordPress\WpdbApprovalStore;
use Pollora\Adi\Infrastructure\WordPress\WpdbConversationStore;
use Pollora\Adi\Infrastructure\WordPress\WpdbRunContent;
use Pollora\Adi\Infrastructure\WordPress\WpdbRunJournal;
use Pollora\Adi\Infrastructure\WordPress\WpdbRunStore;

beforeEach(function (): void {
    global $wpdb;

    (new RunSchema($wpdb))->install();
    $this->runs = new WpdbRunStore($wpdb);
    $this->journal = new WpdbRunJournal($wpdb);
    $this->messages = new WpdbConversationStore($wpdb);
    $this->approvals = new WpdbApprovalStore($wpdb);
    $this->content = new WpdbRunContent($wpdb);
});

/** A run that holds content everywhere, ended or waiting at the given moment. */
function filledRun(object $test, RunStatus $status, string $at): Run
{
    $queued = Run::queue(wp_generate_uuid4(), 'it-content', Trigger::manual(), IdempotencyKey::for('it-content', Trigger::manual(), occurrence: wp_generate_uuid4()), new DateTimeImmutable($at), ['email' => 'a@example.com']);
    $test->runs->add($queued);
    $run = $queued->become(RunStatus::Running, new DateTimeImmutable($at))->become($status, new DateTimeImmutable($at), 'About a@example.com');
    $run = $test->runs->update($run);
    write($test, $run->id);

    return $run;
}

/** What a worker writes about a run. */
function write(object $test, string $runId, int $position = 0): void
{
    $call = new ToolCall('1', 'site/delete', ['email' => 'a@example.com']);
    $test->messages->append($runId, $position, Message::user('a@example.com'));
    $test->journal->record(new RunEvent($runId, RunEventType::ToolStarted, new DateTimeImmutable, ['position' => $position, 'index' => 0, 'ability' => 'site/delete', 'arguments' => $call->arguments]));
    $test->approvals->request(Approval::of($runId, $position, 0, $call, new DateTimeImmutable));
}

/** Everything the tables hold about a run, as text. */
function held(object $test, string $runId): string
{
    $run = $test->runs->find($runId);

    return json_encode([
        $run->inputs,
        $run->reason,
        array_map(static fn (Message $message): string => $message->text, $test->messages->of($runId)),
        array_map(static fn (RunEvent $event): array => $event->details, $test->journal->of($runId)),
        array_map(static fn (Approval $approval): array => [$approval->arguments, $approval->comment], $test->approvals->forRun($runId)),
    ], JSON_THROW_ON_ERROR);
}

/** Purge until nothing is left, as other tests leave runs too. */
function purge(WpdbRunContent $content, string $before): void
{
    while ($content->erase(new DateTimeImmutable($before), 100)) {
    }
}

it('erases the content of runs ended before the cutoff, and nothing else', function (): void {
    $old = filledRun($this, RunStatus::Completed, '2026-01-01 00:00:00 UTC');
    $recent = filledRun($this, RunStatus::Completed, '2026-03-01 00:00:00 UTC');
    $waiting = filledRun($this, RunStatus::AwaitingApproval, '2026-01-01 00:00:00 UTC');

    purge($this->content, '2026-02-01 00:00:00 UTC');

    expect(held($this, $old->id))->not->toContain('a@example.com')
        ->and(held($this, $recent->id))->toContain('a@example.com')
        ->and(held($this, $waiting->id))->toContain('a@example.com');

    // What happened is still told: the run, the call and the request.
    expect($this->runs->find($old->id)->status)->toBe(RunStatus::Completed)
        ->and($this->journal->of($old->id)[0]->details)->toBe(['position' => 0, 'index' => 0, 'ability' => 'site/delete'])
        ->and($this->approvals->forRun($old->id)[0]->ability)->toBe('site/delete');
});

it('erases later what a worker wrote after the run was purged', function (): void {
    $run = filledRun($this, RunStatus::Cancelled, '2026-01-01 00:00:00 UTC');
    purge($this->content, '2026-02-01 00:00:00 UTC');

    write($this, $run->id, 1);
    purge($this->content, '2026-02-01 00:00:00 UTC');

    expect(held($this, $run->id))->not->toContain('a@example.com');
});

/** The tables as version 2 left them. */
function previousTables(RunSchema $schema): void
{
    global $wpdb;

    foreach ([$schema->runs() => 'purged', $schema->events() => 'redacted', $schema->approvals() => 'redacted'] as $table => $column) {
        $wpdb->query($wpdb->prepare('ALTER TABLE %i DROP KEY retention, DROP COLUMN %i', $table, $column));
    }

    update_option('pollora_adi_runs_version', '2');
}

it('does not take for done an update the database refused', function (): void {
    global $wpdb;

    $schema = new RunSchema($wpdb);
    previousTables($schema);
    $refuse = static fn (string $query): string => str_starts_with($query, 'ALTER TABLE') ? 'SELECT 1' : $query;
    add_filter('query', $refuse);

    try {
        expect(fn () => $schema->install())->toThrow(RunStoreException::class)
            ->and(get_option('pollora_adi_runs_version'))->toBe('2');
    } finally {
        remove_filter('query', $refuse);
        $schema->install();
    }
});

it('brings tables of the previous version up to date', function (): void {
    global $wpdb;

    $schema = new RunSchema($wpdb);
    previousTables($schema);
    $schema->install();
    $run = filledRun($this, RunStatus::Completed, '2026-01-01 00:00:00 UTC');
    purge($this->content, '2026-02-01 00:00:00 UTC');

    expect($wpdb->last_error)->toBe('')->and(held($this, $run->id))->not->toContain('a@example.com');
});
