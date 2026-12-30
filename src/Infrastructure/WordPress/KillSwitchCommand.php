<?php

declare(strict_types=1);

namespace Pollora\Adi\Infrastructure\WordPress;

use Closure;
use Pollora\Adi\Application\StopAgents;
use Pollora\Adi\Domain\Exception\AgentNotFoundException;
use Pollora\Adi\Domain\Port\KillSwitch;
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
     * @param  Closure(): KillSwitch  $switch
     */
    public function __construct(private Closure $stop, private Closure $switch) {}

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
        $agent = $arguments[0] ?? null;

        try {
            $cancelled = ($this->stop)()->stop($agent);
            $this->cli('success', sprintf('Stopped. Waiting runs cancelled: %d.', $cancelled));
        } catch (AgentNotFoundException $error) {
            $this->cli('error', $error->getMessage());
        } catch (Throwable $error) {
            // The switch is turned on first: if it holds, say so rather than that nothing happened.
            if ($this->holds($agent)) {
                $this->cli('warning', 'Stopped, but some waiting runs could not be cancelled: '.$error->getMessage());

                return;
            }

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

    private function holds(?string $agent): bool
    {
        try {
            return ($this->switch)()->stops($agent ?? '');
        } catch (Throwable) {
            return false;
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
