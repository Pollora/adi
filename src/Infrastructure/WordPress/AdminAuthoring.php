<?php

declare(strict_types=1);

namespace Pollora\Adi\Infrastructure\WordPress;

/**
 * Whether agents may be created in the admin: what `ADI_ADMIN_AUTHORING` says, and
 * without it everywhere but on a production site.
 */
final class AdminAuthoring
{
    public static function allowed(): bool
    {
        return defined('ADI_ADMIN_AUTHORING')
            ? constant('ADI_ADMIN_AUTHORING') === true
            : wp_get_environment_type() !== 'production';
    }
}
