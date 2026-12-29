<?php

declare(strict_types=1);

namespace Pollora\Adi\Infrastructure\WordPress;

use Closure;
use Pollora\Adi\AgentRegistry;
use Pollora\Adi\Application\StartRun;
use Pollora\Adi\Domain\Agent\Trigger;
use Pollora\Adi\Domain\Agent\TriggerType;
use Pollora\Adi\Domain\Exception\AgentStoppedException;
use Pollora\Adi\Domain\Uuid;
use Throwable;
use WP_Post;

/**
 * Queues a run when an action fires or a schedule is due. Nothing runs in the
 * request that triggers: no model is called there.
 *
 * Nothing that goes wrong here reaches that request: a person saving a post is not
 * to be stopped by an agent.
 */
final class Triggers
{
    /** Fired by WP-Cron with the id of an agent and a recurrence. */
    public const string SCHEDULE_HOOK = 'pollora/adi/scheduled_run';

    /** Actions that hand over a password, a key or a session: no agent is bound to them. */
    private const array CREDENTIAL_HOOKS = [
        'authenticate', 'wp_authenticate', 'wp_authenticate_user', 'check_password', 'wp_set_password',
        'password_reset', 'after_password_reset', 'validate_password_reset', 'retrieve_password_key',
        'set_auth_cookie', 'set_logged_in_cookie', 'wp_create_application_password',
    ];

    /** Tells one request from the next: the same hook fired twice in one starts one run. */
    private readonly string $request;

    private bool $bound = false;

    private bool $starting = false;

    /**
     * @param  Closure(): StartRun  $start  Built only when something triggers.
     */
    public function __construct(private readonly AgentRegistry $agents, private readonly Closure $start)
    {
        $this->request = Uuid::v4();
    }

    /**
     * Call once when your code boots. Agents are bound at the end of `init`, so an
     * action that fires before is not heard.
     */
    public function register(): void
    {
        add_action(self::SCHEDULE_HOOK, $this->due(...), 10, 2);

        if (did_action('init') > 0 && ! doing_action('init')) {
            $this->bind();
        } else {
            add_action('init', $this->bind(...), PHP_INT_MAX);
        }
    }

    /**
     * Take every schedule off the calendar, such as when your plugin is deactivated.
     */
    public function unschedule(): void
    {
        wp_unschedule_hook(self::SCHEDULE_HOOK);
    }

    private function bind(): void
    {
        if ($this->bound) {
            return;
        }

        $this->bound = true;

        try {
            $ids = $this->agents->ids();
        } catch (Throwable $error) {
            $this->log('the triggers could not be read', $error);

            return;
        }

        foreach ($ids as $id) {
            try {
                foreach ($this->agents->triggersOf($id) as $trigger) {
                    match ($trigger->type) {
                        TriggerType::Action => $this->listen($id, $trigger),
                        TriggerType::Schedule => $this->plan($id, $trigger->name),
                        default => null,
                    };
                }
            } catch (Throwable $error) {
                // One broken agent does not stop the others.
                $this->log(sprintf('the triggers of agent "%s" could not be bound', $id), $error);
            }
        }
    }

    private function listen(string $agent, Trigger $trigger): void
    {
        if (in_array($trigger->name, self::CREDENTIAL_HOOKS, true)) {
            error_log(sprintf('adi: agent "%s" may not be triggered by "%s", which hands over a credential.', $agent, $trigger->name));

            return;
        }

        // add_filter, which is what add_action is: the name may be that of a filter, and what
        // it filters goes through untouched.
        add_filter($trigger->name, function (mixed ...$arguments) use ($agent, $trigger): mixed {
            $this->heard($agent, $trigger, $arguments);

            return $arguments[0] ?? null;
        }, 10, 99);
    }

    /**
     * @param  array<array-key, mixed>  $arguments
     */
    private function heard(string $agent, Trigger $trigger, array $arguments): void
    {
        try {
            if ($this->starting || $this->fromAnAgent() || $this->isDraft($arguments)) {
                return;
            }

            $first = $arguments[0] ?? null;

            if ($trigger->when !== '' && (! is_scalar($first) || (string) $first !== $trigger->when)) {
                return;
            }

            $this->start(
                $agent,
                Trigger::action($trigger->name),
                ['hook' => $trigger->name, 'arguments' => HookArguments::capture($arguments, $trigger->when)],
                HookArguments::object($arguments),
                $this->request,
            );
        } catch (Throwable $error) {
            $this->log(sprintf('agent "%s" could not be started', $agent), $error);
        }
    }

    /**
     * Whether an agent is at work: what it writes must not start it, or another, again.
     */
    private function fromAnAgent(): bool
    {
        if (doing_action(RunScheduler::EXECUTE_HOOK)) {
            return true;
        }

        $user = get_current_user_id();

        return $user > 0 && ! (new AgentAccount)->isPerson($user);
    }

    /**
     * Whether this is WordPress keeping a copy or preparing a post, not a change someone made.
     *
     * @param  array<array-key, mixed>  $arguments
     */
    private function isDraft(array $arguments): bool
    {
        if (defined('DOING_AUTOSAVE') && constant('DOING_AUTOSAVE')) {
            return true;
        }

        foreach ($arguments as $argument) {
            if ($argument instanceof WP_Post && ($argument->post_type === 'revision' || $argument->post_status === 'auto-draft')) {
                return true;
            }
        }

        return false;
    }

    private function plan(string $agent, string $recurrence): void
    {
        $arguments = [$agent, $recurrence];

        if (wp_next_scheduled(self::SCHEDULE_HOOK, $arguments) !== false) {
            return;
        }

        $interval = wp_get_schedules()[$recurrence]['interval'] ?? null;

        if ($interval === null) {
            error_log(sprintf('adi: agent "%s" asks for the recurrence "%s", which WP-Cron does not know.', $agent, $recurrence));

            return;
        }

        wp_schedule_event(time() + $interval, $recurrence, self::SCHEDULE_HOOK, $arguments);
    }

    /**
     * A schedule is due.
     */
    private function due(mixed $agent, mixed $recurrence): void
    {
        if (! is_string($agent) || ! is_string($recurrence)) {
            return;
        }

        try {
            $declared = in_array($agent, $this->agents->ids(), true)
                && in_array(Trigger::schedule($recurrence), $this->agents->triggersOf($agent), false);

            if (! $declared) {
                // The agent is gone or no longer asks for it: the event clears itself.
                wp_clear_scheduled_hook(self::SCHEDULE_HOOK, [$agent, $recurrence]);

                return;
            }

            // WP-Cron plans the next event before it fires this one: that date names this occurrence.
            $occurrence = wp_next_scheduled(self::SCHEDULE_HOOK, [$agent, $recurrence]);

            $this->start($agent, Trigger::schedule($recurrence), [], '', (string) ($occurrence === false ? intdiv(time(), 60) : $occurrence));
        } catch (Throwable $error) {
            $this->log(sprintf('agent "%s" could not be started', $agent), $error);
        }
    }

    /**
     * @param  array<string, mixed>  $inputs
     */
    private function start(string $agent, Trigger $trigger, array $inputs, string $object, string $occurrence): void
    {
        // Sending a run writes options: an agent listening to those would start itself without end.
        $this->starting = true;

        try {
            ($this->start)()->start($agent, $trigger, $inputs, null, $object, $occurrence);
        } catch (AgentStoppedException) {
            // Asked for by the person who stopped it: nothing to report.
        } finally {
            $this->starting = false;
        }
    }

    /**
     * The message may hold a query or what a hook carried: only what and where are logged.
     */
    private function log(string $what, Throwable $error): void
    {
        error_log(sprintf('adi: %s (%s at %s:%d)', $what, $error::class, $error->getFile(), $error->getLine()));
    }
}
