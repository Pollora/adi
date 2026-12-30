<?php

declare(strict_types=1);

use Pollora\Adi\Application\UndoRun;
use Pollora\Adi\Domain\Change\RecordedChange;
use Pollora\Adi\Domain\Port\ChangeReversal;
use Pollora\Adi\Domain\Run\Run;
use Pollora\Adi\Infrastructure\WordPress\AgentAccount;
use Pollora\Adi\Infrastructure\WordPress\WpChangeReversal;
use Pollora\Adi\Infrastructure\WordPress\WpdbChangesetStore;
use Pollora\Adi\Infrastructure\WordPress\WpdbRunJournal;
use Pollora\Adi\Infrastructure\WordPress\WpdbRunStore;

/*
 * The real use case, and the ability of UndoRunTest, registered in whichever process runs.
 */

/** Writes one field of a post, and can say and undo it. */
final class UndoablePostField extends WP_Ability
{
    /** @return list<array<string, mixed>> */
    public function preview(mixed $input): array
    {
        return [['type' => 'post', 'id' => (string) $input['id'], 'before' => $this->state('post', (string) $input['id'], [$input['field']]), 'after' => [$input['field'] => $input['value']]]];
    }

    /** @return array<string, mixed> */
    public function state(string $type, string $id, array $fields): array
    {
        clean_post_cache((int) $id);
        $post = get_post((int) $id);

        return array_combine($fields, array_map(static fn (string $field): string => $post->{$field}, $fields));
    }

    public function createdId(mixed $result): ?string
    {
        return null;
    }

    public function restore(string $type, string $id, ?array $before): bool
    {
        return wp_update_post(wp_slash(['ID' => (int) $id] + $before)) !== 0;
    }
}

function registerUndoableAbility(string $name): void
{
    // The registry refuses a name twice, and each process registers what it reads.
    if (wp_has_ability($name)) {
        return;
    }

    WP_Abilities_Registry::get_instance()->register($name, [
        'label' => 'Write',
        'description' => 'Write a field.',
        'category' => 'site',
        'input_schema' => ['type' => 'object', 'properties' => ['id' => ['type' => 'integer'], 'field' => ['type' => 'string'], 'value' => ['type' => 'string']]],
        'permission_callback' => static fn (): bool => current_user_can('edit_posts'),
        'execute_callback' => static fn (array $input): array => ['id' => wp_update_post(wp_slash(['ID' => $input['id'], $input['field'] => $input['value']]))],
        'meta' => ['annotations' => ['readonly' => false, 'destructive' => false]],
        'ability_class' => UndoablePostField::class,
    ]);
}

/**
 * @param  string|null  $die  Set to stop the process after the first restore, as a crash would.
 */
function undoRun(?string $die = null): UndoRun
{
    global $wpdb;

    $changesets = new WpdbChangesetStore($wpdb);

    foreach ($wpdb->get_col("SELECT DISTINCT ability FROM {$wpdb->prefix}adi_changesets WHERE ability LIKE 'it/undo-%'") as $name) {
        registerUndoableAbility($name);
    }

    $reversal = new class(new WpChangeReversal, $die !== null) implements ChangeReversal
    {
        public function __construct(private readonly ChangeReversal $real, private readonly bool $dies) {}

        public function restorable(RecordedChange $change): bool
        {
            return $this->real->restorable($change);
        }

        public function current(Run $run, RecordedChange $change, array $fields): ?array
        {
            return $this->real->current($run, $change, $fields);
        }

        public function restore(Run $run, RecordedChange $change): ?string
        {
            $error = $this->real->restore($run, $change);

            if ($this->dies) {
                exit(0);
            }

            return $error;
        }
    };

    return new UndoRun(new WpdbRunStore($wpdb), new WpdbRunJournal($wpdb), $changesets, $reversal, new AgentAccount);
}
