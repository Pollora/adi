<?php

declare(strict_types=1);

namespace Pollora\Adi\Infrastructure\WordPress;

use Closure;
use Pollora\Adi\AgentRegistry;
use Pollora\Adi\Domain\Exception\AgentAccountException;
use Pollora\Adi\Domain\Port\ToolGateway;
use Pollora\Adi\Domain\Run\Run;
use Pollora\Adi\Domain\Tool\ToolCall;
use Pollora\Adi\Domain\Tool\ToolDefinition;
use Pollora\Adi\Domain\Tool\ToolEffect;
use Pollora\Adi\Domain\Tool\ToolResult;
use Throwable;
use WP_Ability;
use WP_Error;
use WP_User;

/**
 * Offers the abilities of the site to a model, and runs them as the agent user.
 *
 * A call goes through when the agent declares the ability and the ability's own
 * permission check accepts the agent user. A run someone asked for is also held
 * to that person's rights: the check must accept them too, and while the ability
 * runs the agent user has no capability they lack.
 */
final class AbilityToolGateway implements ToolGateway
{
    /**
     * @param  int  $maxResultBytes  Longer results are cut before going back to the model, which pays for every byte.
     */
    public function __construct(
        private readonly AgentRegistry $agents,
        private readonly AgentAccount $account = new AgentAccount,
        private readonly int $maxResultBytes = 16_000,
    ) {}

    /**
     * {@inheritDoc}
     */
    public function describe(array $abilities): array
    {
        $tools = [];

        foreach ($abilities as $name) {
            $ability = wp_has_ability($name) ? wp_get_ability($name) : null;

            if (! $ability instanceof WP_Ability) {
                continue;
            }

            $annotations = (array) ($ability->get_meta()['annotations'] ?? []);

            $tools[] = new ToolDefinition(
                $name,
                $ability->get_description(),
                $ability->get_input_schema(),
                ToolEffect::fromAnnotations(
                    isset($annotations['readonly']) ? (bool) $annotations['readonly'] : null,
                    isset($annotations['destructive']) ? (bool) $annotations['destructive'] : null,
                ),
            );
        }

        return $tools;
    }

    /**
     * {@inheritDoc}
     */
    public function execute(ToolCall $call, Run $run): ToolResult
    {
        // The caller checks this too. A tool that writes to a site is worth asking twice.
        if (! $this->agents->has($run->agentId) || ! $this->agents->get($run->agentId)->mayUse($call->ability)) {
            return ToolResult::failure($call, 'This agent may not use this ability.');
        }

        if (! $call->readable) {
            return ToolResult::failure($call, 'The arguments of this call could not be read.');
        }

        $ability = wp_has_ability($call->ability) ? wp_get_ability($call->ability) : null;

        if (! $ability instanceof WP_Ability) {
            return ToolResult::failure($call, 'This ability is not available on this site.');
        }

        // An ability without an input schema refuses any input, even an empty one.
        $input = $call->arguments === [] && $ability->get_input_schema() === [] ? null : $call->arguments;
        $previousUser = get_current_user_id();
        $ceiling = null;

        try {
            $agentUser = $this->account->id($run->agentId);

            if ($run->initiatedBy !== null && $run->initiatedBy !== $agentUser) {
                wp_set_current_user($run->initiatedBy);

                if ($this->permissionOf($ability, $input) !== true) {
                    return ToolResult::failure($call, 'The person who asked for this run is not allowed to do this.');
                }

                $ceiling = $this->ceiling($agentUser, $run->initiatedBy);
                add_filter('user_has_cap', $ceiling, PHP_INT_MAX, 4);
            }

            wp_set_current_user($agentUser);

            return $this->result($call, $ability->execute($input));
        } catch (AgentAccountException) {
            return ToolResult::failure($call, 'This site has no user to run the ability as.');
        } catch (Throwable) {
            // The message may hold a query, a path or a key: none of it goes to the model.
            return ToolResult::failure($call, 'The ability stopped on an error.');
        } finally {
            if ($ceiling instanceof Closure) {
                remove_filter('user_has_cap', $ceiling, PHP_INT_MAX);
            }

            wp_set_current_user($previousUser);
        }
    }

    /**
     * What the ability answers to the current user about this input, prepared as execute() would.
     */
    private function permissionOf(WP_Ability $ability, mixed $input): mixed
    {
        // Since WordPress 7.2, permission callbacks expect prepared input.
        if (version_compare(wp_get_wp_version(), '7.2', '>=')) {
            $input = $ability->prepare_input($input);

            if ($input instanceof WP_Error) {
                // execute() reports the same error to the model.
                return true;
            }
        }

        return $ability->check_permissions($input);
    }

    /**
     * A filter taking from the agent user every capability the person lacks.
     *
     * It asks about the capability as requested, with its object: editing one post
     * does not need the same right for its author as for someone else.
     *
     * @return Closure(array<string, bool>, list<string>, array<int, mixed>, WP_User): array<string, bool>
     */
    private function ceiling(int $agentUser, int $person): Closure
    {
        return static function (array $granted, array $needed, array $request, WP_User $user) use ($agentUser, $person): array {
            if ($user->ID !== $agentUser || user_can($person, (string) $request[0], ...array_slice($request, 2))) {
                return $granted;
            }

            foreach ($needed as $capability) {
                $granted[$capability] = false;
            }

            return $granted;
        };
    }

    /**
     * Turn what the ability gave into what the model reads.
     */
    private function result(ToolCall $call, mixed $result): ToolResult
    {
        if ($result instanceof WP_Error) {
            return ToolResult::failure($call, match ($result->get_error_code()) {
                // Written by core about the arguments: the model can correct them.
                'ability_invalid_input', 'ability_missing_input_schema' => $result->get_error_message(),
                'ability_invalid_permissions' => 'The agent user is not allowed to do this.',
                default => sprintf('The ability failed (%s).', $result->get_error_code()),
            });
        }

        $json = wp_json_encode($result);

        if ($json === false) {
            return ToolResult::failure($call, 'The ability returned something that cannot be read.');
        }

        if (strlen($json) <= $this->maxResultBytes) {
            return ToolResult::success($call, json_decode($json, true));
        }

        return ToolResult::success($call, [
            'truncated' => true,
            'notice' => sprintf('The result was %d bytes long and was cut. Ask for less to see all of it.', strlen($json)),
            'partial' => mb_strcut($json, 0, $this->maxResultBytes, 'UTF-8'),
        ]);
    }
}
