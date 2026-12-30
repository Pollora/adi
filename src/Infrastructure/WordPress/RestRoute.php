<?php

declare(strict_types=1);

namespace Pollora\Adi\Infrastructure\WordPress;

use Closure;
use Pollora\Adi\Domain\Access\Capability;
use Throwable;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Registers one route of `adi/v1`: a right is asked, and a failure says nothing of the site.
 *
 * @internal
 */
final readonly class RestRoute
{
    public const string NAMESPACE = 'adi/v1';

    public const string UUID = '(?P<id>[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12})';

    public const string AGENT = '[a-z0-9]+(?:-[a-z0-9]+)*';

    public function __construct(private AgentAccount $account) {}

    /**
     * Run now, or once WordPress builds its routes.
     *
     * @param  Closure(): void  $routes
     */
    public function onInit(Closure $routes): void
    {
        if (did_action('rest_api_init') > 0) {
            $routes();
        } else {
            add_action('rest_api_init', $routes);
        }
    }

    /**
     * @param  non-falsy-string  $route
     * @param  Closure(WP_REST_Request<array<string, mixed>>): (WP_REST_Response|WP_Error)  $answer
     * @param  array<string, array<string, mixed>>  $arguments
     * @param  (Closure(): (true|WP_Error))|null  $also  Asked once the right is held.
     */
    public function add(string $method, string $route, Capability $capability, Closure $answer, array $arguments = [], ?Closure $also = null): void
    {
        register_rest_route(self::NAMESPACE, $route, [
            'methods' => $method,
            'permission_callback' => function () use ($capability, $also): true|WP_Error {
                if (! $this->account->may(get_current_user_id(), $capability)) {
                    return new WP_Error('adi_forbidden', 'You are not allowed to do this.', ['status' => rest_authorization_required_code()]);
                }

                return $also instanceof Closure ? $also() : true;
            },
            'callback' => static function (WP_REST_Request $request) use ($answer): WP_REST_Response|WP_Error {
                try {
                    return $answer($request);
                } catch (Throwable $error) {
                    // A message may hold a query or a path: it goes to the log only.
                    error_log(sprintf('adi: REST %s failed (%s at %s:%d)', $request->get_route(), $error::class, $error->getFile(), $error->getLine()));

                    return new WP_Error('adi_error', 'The request could not be answered.', ['status' => 500]);
                }
            },
            'args' => $arguments,
        ]);
    }

    public static function notFound(string $message): WP_Error
    {
        return new WP_Error('adi_not_found', $message, ['status' => 404]);
    }
}
