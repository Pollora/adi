<?php

declare(strict_types=1);

use Pollora\Adi\AgentBuilder;
use Pollora\Adi\AgentRegistry;
use Pollora\Adi\Domain\Agent\Trigger;
use Pollora\Adi\Domain\Change\ChangeStatus;
use Pollora\Adi\Domain\Exception\ChangesetException;
use Pollora\Adi\Domain\Run\IdempotencyKey;
use Pollora\Adi\Domain\Run\Run;
use Pollora\Adi\Domain\Run\RunStatus;
use Pollora\Adi\Domain\Tool\ToolCall;
use Pollora\Adi\Infrastructure\WordPress\AbilityToolGateway;
use Pollora\Adi\Infrastructure\WordPress\AgentAccount;
use Pollora\Adi\Infrastructure\WordPress\Capabilities;
use Pollora\Adi\Infrastructure\WordPress\RunSchema;
use Pollora\Adi\Infrastructure\WordPress\WpdbChangesetStore;
use Pollora\Adi\Infrastructure\WordPress\WpdbRunContent;
use Pollora\Adi\Infrastructure\WordPress\WpdbRunStore;

require_once __DIR__.'/run.php';
require_once __DIR__.'/undo.php';

/**
 * A completed run that wrote these fields of one post, through the gateway.
 *
 * @param  list<array{string, string}>  $writes  Field and value.
 * @return object{post: int, run: Run, person: int, statuses: Closure, read: Closure}
 */
function writtenRun(array $writes, string $content = 'Body'): object
{
    global $wpdb;

    (new RunSchema($wpdb))->install();
    (new Capabilities)->install();
    $suffix = bin2hex(random_bytes(6));
    $agent = 'it-'.$suffix;
    $name = 'it/undo-'.$suffix;
    registerUndoableAbility($name);
    $agents = new AgentRegistry;
    $agents->add((new AgentBuilder($agent))->instructions('Write.')->uses($name));
    $user = (new AgentAccount)->id($agent);
    get_userdata($user)->add_cap('edit_posts');
    get_userdata($user)->add_cap('edit_others_posts');

    // Written by someone allowed to post any HTML.
    kses_remove_filters();
    $post = wp_insert_post(wp_slash(['post_title' => 'Old', 'post_excerpt' => 'Before', 'post_content' => $content, 'post_status' => 'draft']));
    kses_init_filters();

    $runs = new WpdbRunStore($wpdb);
    $changesets = new WpdbChangesetStore($wpdb);
    $gateway = new AbilityToolGateway($agents, changesets: $changesets);
    $run = Run::queue(wp_generate_uuid4(), $agent, Trigger::manual(), IdempotencyKey::for($agent, Trigger::manual()), new DateTimeImmutable);
    $runs->add($run);

    foreach ($writes as $index => [$field, $value]) {
        expect($gateway->execute(new ToolCall((string) $index, $name, ['id' => $post, 'field' => $field, 'value' => $value], position: 1, index: $index), $run)->error)->toBeNull();
    }

    $runs->update($runs->update($run->become(RunStatus::Running, new DateTimeImmutable))->become(RunStatus::Completed, new DateTimeImmutable));

    return (object) [
        'post' => $post,
        'run' => $run,
        'person' => wp_insert_user(['user_login' => 'editor-'.$suffix, 'user_pass' => wp_generate_password(), 'role' => 'editor']),
        'statuses' => static fn (): array => array_map(static fn ($change): ChangeStatus => $change->status, $changesets->of($run->id)),
        'read' => static function (string $field) use ($post): string {
            clean_post_cache($post);

            return get_post($post)->{$field};
        },
    ];
}

/**
 * Undo in other processes, released at once.
 *
 * @return list<array{won: bool, errors: list<string>}|null> Null for a process that died.
 */
function undoInProcesses(object $written, int $count, string ...$more): array
{
    $signal = sys_get_temp_dir().'/adi-undo-'.bin2hex(random_bytes(6));
    $processes = [];

    for ($i = 0; $i < $count; $i++) {
        $process = proc_open([PHP_BINARY, __DIR__.'/undo-worker.php', $written->run->id, $signal, (string) $written->person, ...$more], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $processes[] = [$process, $pipes];
    }

    foreach ($processes as [, $pipes]) {
        fgets($pipes[1]);
    }

    touch($signal);
    $answers = [];

    foreach ($processes as [$process, $pipes]) {
        $output = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);
        proc_close($process);
        $answers[] = json_decode($output, true) ?? ($errors === '' ? null : ['won' => false, 'errors' => [$errors]]);
    }

    unlink($signal);

    return $answers;
}

it('puts back what a run wrote, HTML the agent may not write included', function (): void {
    $html = '<p>Before "quoted" \\ é</p><iframe src="https://example.com/"></iframe>';
    $written = writtenRun([['post_content', 'Replaced'], ['post_title', 'New'], ['post_title', 'Newer']], $html);
    $filtered = has_filter('content_save_pre', 'wp_filter_post_kses');
    $current = get_current_user_id();

    try {
        $reversal = undoRun()->undo($written->run->id, $written->person);

        expect($reversal->complete())->toBeTrue()
            ->and($reversal->restored)->toBe(3)
            ->and(($written->read)('post_title'))->toBe('Old')
            ->and(($written->read)('post_content'))->toBe($html)
            ->and(($written->statuses)())->toBe([ChangeStatus::Undone, ChangeStatus::Undone, ChangeStatus::Undone])
            ->and(has_filter('content_save_pre', 'wp_filter_post_kses'))->toBe($filtered)
            ->and(get_current_user_id())->toBe($current)
            ->and(fn () => undoRun()->undo($written->run->id, $written->person))->toThrow(ChangesetException::class, 'nothing left');
    } finally {
        wp_delete_post($written->post, true);
    }
});

it('writes nothing over what a person changed since the run', function (): void {
    $written = writtenRun([['post_title', 'New'], ['post_excerpt', 'After']]);

    try {
        wp_update_post(['ID' => $written->post, 'post_title' => 'Edited by someone']);
        $reversal = undoRun()->undo($written->run->id, $written->person);

        expect($reversal->conflicts)->toHaveCount(1)
            ->and($reversal->restored)->toBe(0)
            ->and(($written->read)('post_excerpt'))->toBe('After')
            ->and(($written->read)('post_title'))->toBe('Edited by someone')
            ->and(($written->statuses)())->toBe([ChangeStatus::Applied, ChangeStatus::Applied]);
    } finally {
        wp_delete_post($written->post, true);
    }
});

it('lets one of two processes undo a run', function (): void {
    $written = writtenRun([['post_title', 'New'], ['post_excerpt', 'After']]);

    try {
        $answers = undoInProcesses($written, 3);

        expect(array_merge(...array_column($answers, 'errors')))->toBe([])
            ->and(count(array_filter(array_column($answers, 'won'))))->toBe(1)
            ->and(($written->read)('post_title'))->toBe('Old')
            ->and(($written->read)('post_excerpt'))->toBe('Before');
    } finally {
        wp_delete_post($written->post, true);
    }
});

it('carries on an undo whose process died', function (): void {
    $written = writtenRun([['post_title', 'New'], ['post_excerpt', 'After']]);

    try {
        undoInProcesses($written, 1, 'die');

        expect(($written->read)('post_excerpt'))->toBe('Before')
            ->and(($written->read)('post_title'))->toBe('New')
            ->and(($written->statuses)())->toBe([ChangeStatus::Applied, ChangeStatus::Undoing]);

        $reversal = undoRun()->undo($written->run->id, $written->person);

        expect($reversal->complete())->toBeTrue()
            ->and($reversal->restored)->toBe(1)
            ->and(($written->read)('post_title'))->toBe('Old')
            ->and(($written->statuses)())->toBe([ChangeStatus::Undone, ChangeStatus::Undone]);
    } finally {
        wp_delete_post($written->post, true);
    }
});

it('writes and removes nothing once a purge erased what was there before', function (): void {
    global $wpdb;

    $written = writtenRun([['post_title', 'New'], ['post_excerpt', 'After']]);

    try {
        $content = new WpdbRunContent($wpdb);

        while ($content->eraseChanges(new DateTimeImmutable('+1 minute'), 200)) {
        }

        $reversal = undoRun()->undo($written->run->id, $written->person);

        expect($reversal->restored)->toBe(0)
            ->and($reversal->unrestored)->toHaveCount(2)
            ->and(($written->read)('post_title'))->toBe('New')
            ->and(($written->read)('post_excerpt'))->toBe('After')
            ->and(($written->read)('post_status'))->toBe('draft');
    } finally {
        wp_delete_post($written->post, true);
    }
});

it('counts a restore the ability says failed as not done', function (): void {
    $written = writtenRun([['post_title', 'New']]);

    try {
        // WordPress then refuses the write, and the ability answers false.
        add_filter('wp_insert_post_empty_content', '__return_true');
        $reversal = undoRun()->undo($written->run->id, $written->person);

        expect($reversal->restored)->toBe(0)
            ->and($reversal->unrestored[0]->why)->toBe('The ability reported a failure.')
            ->and(($written->statuses)())->toBe([ChangeStatus::Undoing]);
    } finally {
        remove_filter('wp_insert_post_empty_content', '__return_true');
        wp_delete_post($written->post, true);
    }
});
