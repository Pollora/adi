<?php

declare(strict_types=1);

namespace Pollora\Adi\Infrastructure\WordPress;

use Closure;
use Pollora\Adi\AgentRegistry;
use Pollora\Adi\Application\StartRun;
use Pollora\Adi\Domain\Agent\Trigger;
use Pollora\Adi\Domain\Agent\TriggerType;
use Pollora\Adi\Domain\Uuid;
use Throwable;

/**
 * `wp adi run <agent>`: queues a run of an agent that accepts to be started this way.
 */
final readonly class RunCommand
{
    /** The class of WP-CLI, named as text: it is only there on the command line. */
    private const string CLI = 'WP_CLI';

    /**
     * @param  Closure(): StartRun  $start
     */
    public function __construct(private AgentRegistry $agents, private Closure $start) {}

    /**
     * Call once when your code boots. Does nothing outside WP-CLI.
     */
    public function register(): void
    {
        $this->cli('add_command', 'adi run', $this);
    }

    /**
     * Queue a run of an agent.
     *
     * The run is carried in the background, with the rights of the agent, bounded by those of `--user` when one is given.
     *
     * ## OPTIONS
     *
     * <agent>
     * : Id of the agent.
     *
     * [--input=<json>]
     * : What the agent works on, as a JSON object.
     *
     * [--dry-run]
     * : Propose the changes instead of making them.
     *
     * ## EXAMPLES
     *
     *     wp adi run seo-writer --input='{"post":42}' --user=editor
     *
     * @param  list<string>  $arguments
     * @param  array<string, string|bool>  $options
     */
    public function __invoke(array $arguments, array $options = []): void
    {
        $agent = $arguments[0] ?? '';

        try {
            if (! in_array($agent, $this->agents->ids(), true) || ! $this->acceptsCommands($agent)) {
                $this->say('error', sprintf('No agent "%s" can be started from the command line: declare #[OnCommand] on it.', $agent));

                return;
            }

            $inputs = isset($options['input']) ? json_decode((string) $options['input'], true) : [];

            if (! is_array($inputs)) {
                $this->say('error', 'The input is not a JSON object.');

                return;
            }

            $user = get_current_user_id();
            $run = ($this->start)()->start($agent, Trigger::command('run'), $inputs, $user > 0 ? $user : null, '', Uuid::v4(), ($options['dry-run'] ?? false) !== false);
        } catch (Throwable $error) {
            $this->say('error', $error->getMessage());

            return;
        }

        $this->say('success', $run === null ? 'This work already has a run.' : sprintf('Run %s queued.', $run->id));
    }

    private function acceptsCommands(string $agent): bool
    {
        // An agent switched off has no trigger left: StartRun says why, better than "no command".
        if (! $this->agents->isEnabled($agent)) {
            return true;
        }

        foreach ($this->agents->triggersOf($agent) as $trigger) {
            if ($trigger->type === TriggerType::Command) {
                return true;
            }
        }

        return false;
    }

    private function say(string $how, string $message): void
    {
        $this->cli($how, $message);
    }

    /**
     * Call WP-CLI, when it is there.
     */
    private function cli(string $method, mixed ...$arguments): void
    {
        $callable = [self::CLI, $method];

        if (is_callable($callable)) {
            call_user_func_array($callable, $arguments);
        }
    }
}
