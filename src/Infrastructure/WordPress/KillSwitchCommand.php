<?php

declare(strict_types=1);

namespace Pollora\Adi\Infrastructure\WordPress;

use Closure;
use Pollora\Adi\Application\StopAgents;
use Throwable;

/**
 * `wp adi stop [<agent>]` and `wp adi resume [<agent>]`.
 */
final readonly class KillSwitchCommand
{
    /** The class of WP-CLI, named as text: it is only there on the command line. */
    private const string CLI = 'WP_CLI';

    /**
     * @param  Closure(): StopAgents  $stop
     */
    public function __construct(private Closure $stop) {}

    /**
     * Call once when your code boots. Does nothing outside WP-CLI.
     */
    public function register(): void
    {
        $this->cli('add_command', 'adi stop', $this->stop(...));
        $this->cli('add_command', 'adi resume', $this->resume(...));
    }

    /**
     * Stop all agents, or one. Waiting runs are cancelled.
     *
     * ## OPTIONS
     *
     * [<agent>]
     * : Id of the agent; all of them when left out.
     *
     * @param  list<string>  $arguments
     */
    public function stop(array $arguments): void
    {
        try {
            $cancelled = ($this->stop)()->stop($arguments[0] ?? null);
            $this->cli('success', sprintf('Stopped. Waiting runs cancelled: %d.', $cancelled));
        } catch (Throwable $error) {
            $this->cli('error', $error->getMessage());
        }
    }

    /**
     * Let all agents, or one stopped by name, work again. Cancelled runs stay cancelled.
     *
     * ## OPTIONS
     *
     * [<agent>]
     * : Id of the agent stopped by name; the stop of all of them when left out.
     *
     * @param  list<string>  $arguments
     */
    public function resume(array $arguments): void
    {
        try {
            ($this->stop)()->resume($arguments[0] ?? null);
            $this->cli('success', 'Resumed.');
        } catch (Throwable $error) {
            $this->cli('error', $error->getMessage());
        }
    }

    private function cli(string $method, mixed ...$arguments): void
    {
        $callable = [self::CLI, $method];

        if (is_callable($callable)) {
            call_user_func_array($callable, $arguments);
        }
    }
}
