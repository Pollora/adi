<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Port;

use Pollora\Adi\Domain\Exception\InvalidSiteSettingsException;
use Pollora\Adi\Domain\Settings\SiteSettings;

/**
 * Keeps what the admin set on models and content.
 */
interface SiteSettingsStore
{
    /**
     * @throws InvalidSiteSettingsException When what was kept cannot be read.
     */
    public function read(): SiteSettings;

    /**
     * @param  int  $userId  Who changed them.
     *
     * @throws InvalidSiteSettingsException When they cannot be kept.
     */
    public function save(SiteSettings $settings, int $userId): void;
}
