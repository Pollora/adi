<?php

declare(strict_types=1);

namespace Pollora\Adi\Infrastructure\WordPress;

use Closure;
use Pollora\Adi\AgentRegistry;
use Pollora\Adi\Application\StopAgents;
use Pollora\Adi\Domain\Access\Capability;
use Pollora\Adi\Domain\Exception\InvalidAgentDefinitionException;
use Pollora\Adi\Domain\Port\KillSwitch;
use Throwable;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * `adi/v1/kill-switch`: stops all agents or one, and lets them work again, for a
 * signed in person with adi_kill_switch.
 */
final readonly class RestKillSwitch
{
    private RestRoute $route;

    /**
     * @param  Closure(): StopAgents  $stop
     * @param  Closure(): KillSwitch  $switch
     * @param  bool  $applicationPasswordsMayDecide  Let an integration stop and resume.
     */
    public function __construct(
        private AgentRegistry $agents,
        private Closure $stop,
        private Closure $switch,
        AgentAccount $account = new AgentAccount,
        private bool $applicationPasswordsMayDecide = false,
    ) {
        $this->route = new RestRoute($account);
    }

    /**
     * Call once when your code boots.
     */
    public function register(): void
    {
        $this->route->onInit($this->routes(...));
    }

    private function routes(): void
    {
        $this->route->add(WP_REST_Server::CREATABLE, '/kill-switch', Capability::KillSwitch, $this->act(...), [
            'action' => ['type' => 'string', 'required' => true, 'enum' => ['stop', 'resume']],
            'agent' => ['type' => 'string', 'maxLength' => 191, 'pattern' => '^'.RestRoute::AGENT.'\z'],
        ], $this->personOnly(...));
    }

    private function personOnly(): true|WP_Error
    {
        return $this->applicationPasswordsMayDecide || rest_get_authenticated_app_password() === null
            ? true
            : new WP_Error('adi_person_required', 'This is decided by a person signed in to the site, not with an application password.', ['status' => 403]);
    }

    /**
     * @param  WP_REST_Request<array<string, mixed>>  $request
     */
    private function act(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $agent = $request->has_param('agent') ? (string) $request['agent'] : null;

        if ($agent !== null && ! $this->agents->has($agent)) {
            return RestRoute::notFound('There is no such agent.');
        }

        if ($request['action'] === 'resume') {
            ($this->stop)()->resume($agent);

            return new WP_REST_Response(['cancelled' => 0, 'complete' => true]);
        }

        try {
            return new WP_REST_Response(['cancelled' => ($this->stop)()->stop($agent), 'complete' => true]);
        } catch (InvalidAgentDefinitionException $error) {
            return new WP_Error('adi_agent_invalid', $error->getMessage(), ['status' => 400]);
        } catch (Throwable $error) {
            // The switch is turned on first: if it holds, say so rather than that nothing happened.
            if (! ($this->switch)()->stops($agent ?? '')) {
                throw $error;
            }

            error_log(sprintf('adi: stopped, but a waiting run could not be cancelled (%s)', $error::class));

            return new WP_REST_Response(['cancelled' => 0, 'complete' => false]);
        }
    }
}
