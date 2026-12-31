<?php

declare(strict_types=1);

namespace Pollora\Adi\Infrastructure\WordPress;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Pollora\Adi\Domain\Exception\InvalidSiteSettingsException;
use Pollora\Adi\Domain\Port\SiteSettingsStore;
use Pollora\Adi\Domain\Run\Retention;
use Pollora\Adi\Domain\Settings\SiteSettings;
use wpdb;

/**
 * One option, read from the database past the object cache, so that a database that
 * does not answer is not taken for "nothing restricted".
 */
final readonly class WpdbSiteSettingsStore implements SiteSettingsStore
{
    public const string OPTION = 'adi_site_settings';

    public function __construct(private wpdb $database) {}

    /**
     * {@inheritDoc}
     */
    public function read(): SiteSettings
    {
        $stored = $this->database->get_var($this->database->prepare(
            'SELECT option_value FROM %i WHERE option_name = %s',
            $this->database->options,
            self::OPTION,
        ));

        if ($this->database->last_error !== '') {
            throw InvalidSiteSettingsException::unreadable();
        }

        if ($stored === null) {
            return new SiteSettings;
        }

        $data = json_decode($stored, true);

        if (! is_array($data)) {
            throw InvalidSiteSettingsException::unreadable();
        }

        return new SiteSettings(
            $this->lists($data['tiers'] ?? []),
            $this->lists($data['providers'] ?? []),
            $this->retention($data['retention'] ?? null),
            $this->lists(['link' => $data['link_domains'] ?? []])['link'] ?? [],
        );
    }

    /**
     * {@inheritDoc}
     */
    public function save(SiteSettings $settings, int $userId): void
    {
        $retention = $settings->retention;
        $written = $settings->isEmpty()
            ? $this->database->delete($this->database->options, ['option_name' => self::OPTION])
            : $this->database->replace($this->database->options, ['option_name' => self::OPTION, 'autoload' => 'off', 'option_value' => Json::encode([
                'tiers' => $settings->tiers,
                'providers' => $settings->providers,
                'link_domains' => $settings->linkDomains,
                'retention' => $retention instanceof Retention ? [
                    'days' => $retention->days,
                    'redacted' => $retention->redacted,
                    'changeset_days' => $retention->changesetDays,
                    'pending_days' => $retention->pendingDays,
                ] : null,
                'by' => $userId,
                'at' => (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format(DATE_ATOM),
            ])]);

        if ($written === false) {
            throw InvalidSiteSettingsException::unsaved();
        }
    }

    /**
     * @return array<string, list<string>>
     */
    private function lists(mixed $value): array
    {
        if (! is_array($value)) {
            throw InvalidSiteSettingsException::unreadable();
        }

        $lists = [];

        foreach ($value as $key => $names) {
            if (! is_array($names) || array_filter($names, is_string(...)) !== $names) {
                throw InvalidSiteSettingsException::unreadable();
            }

            $lists[(string) $key] = array_values($names);
        }

        return $lists;
    }

    private function retention(mixed $value): ?Retention
    {
        if ($value === null) {
            return null;
        }

        if (! is_array($value) || ! is_int($value['days'] ?? null) || ! is_bool($value['redacted'] ?? null)
            || ! is_int($value['changeset_days'] ?? null) || ! is_int($value['pending_days'] ?? null)) {
            throw InvalidSiteSettingsException::unreadable();
        }

        try {
            return new Retention($value['days'], $value['redacted'], $value['changeset_days'], $value['pending_days']);
        } catch (InvalidArgumentException) {
            throw InvalidSiteSettingsException::unreadable();
        }
    }
}
