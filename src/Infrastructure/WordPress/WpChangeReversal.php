<?php

declare(strict_types=1);

namespace Pollora\Adi\Infrastructure\WordPress;

use Closure;
use Pollora\Adi\Domain\Change\Change;
use Pollora\Adi\Domain\Change\RecordedChange;
use Pollora\Adi\Domain\Exception\ChangesetException;
use Pollora\Adi\Domain\Port\ChangeReversal;
use Pollora\Adi\Domain\Run\Run;
use Throwable;
use WP_Ability;
use WP_Error;

/**
 * Restores through the ability that made the change, as the user of the agent.
 *
 * The HTML filters of WordPress are off while it writes: what goes back is what the
 * site held, which someone allowed to post scripts may have written.
 */
final readonly class WpChangeReversal implements ChangeReversal
{
    public function __construct(private AgentAccount $account = new AgentAccount) {}

    /**
     * {@inheritDoc}
     */
    public function restorable(RecordedChange $change): bool
    {
        $ability = $this->ability($change);

        if (! $ability instanceof WP_Ability || ! is_callable([$ability, 'state']) || ! is_callable([$ability, 'restore'])) {
            return false;
        }

        $restorable = [$ability, 'restorable'];

        return ! is_callable($restorable) || $restorable() === true;
    }

    /**
     * {@inheritDoc}
     */
    public function current(Run $run, RecordedChange $change, array $fields): ?array
    {
        $what = $change->change;
        $state = [$this->ability($change), 'state'];

        if (! $what instanceof Change || $what->objectId === null || ! is_callable($state)) {
            throw ChangesetException::unreadable($change->ability);
        }

        $read = $this->asAgent($run, static fn (): mixed => $state($what->type, $what->objectId, $fields));

        if (! is_array($read)) {
            return null;
        }

        /** @var array{state: array<array-key, mixed>} $stored */
        $stored = Json::decode(Json::encode(['state' => $read]));

        return $stored['state'];
    }

    /**
     * {@inheritDoc}
     */
    public function restore(Run $run, RecordedChange $change): ?string
    {
        $what = $change->change;
        $restore = [$this->ability($change), 'restore'];

        if (! $what instanceof Change || $what->objectId === null || ! is_callable($restore)) {
            return 'This change cannot be put back.';
        }

        try {
            $result = $this->asAgent($run, static fn (): mixed => $restore($what->type, $what->objectId, $what->before));
        } catch (Throwable $error) {
            error_log(sprintf('adi: change %d could not be restored (%s at %s:%d)', $change->id, $error::class, $error->getFile(), $error->getLine()));

            return 'The ability stopped on an error.';
        }

        return match (true) {
            $result instanceof WP_Error => $result->get_error_message(),
            $result === false => 'The ability reported a failure.',
            default => null,
        };
    }

    private function ability(RecordedChange $change): ?WP_Ability
    {
        return wp_has_ability($change->ability) ? wp_get_ability($change->ability) : null;
    }

    /**
     * @param  Closure(): mixed  $work
     */
    private function asAgent(Run $run, Closure $work): mixed
    {
        $previousUser = get_current_user_id();
        $filtered = has_filter('content_save_pre', 'wp_filter_post_kses') !== false;

        try {
            wp_set_current_user($this->account->id($run->agentId));
            // After the change of user, which puts the filters back for an agent without unfiltered_html.
            kses_remove_filters();

            return $work();
        } finally {
            wp_set_current_user($previousUser);
            $filtered ? kses_init_filters() : kses_remove_filters();
        }
    }
}
