<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Settings;

use Pollora\Adi\Domain\Run\Retention;

/**
 * What the admin set on models and content. A tier or a sensitivity left out is not set.
 */
final readonly class SiteSettings
{
    /**
     * @param  array<string, list<string>>  $tiers  Models of a tier, as `provider/model`, the preferred one first.
     * @param  array<string, list<string>>  $providers  Providers a sensitivity of data may reach; an empty list is none.
     * @param  list<string>  $linkDomains  Domains, besides that of the site, agents may link to.
     */
    public function __construct(
        public array $tiers = [],
        public array $providers = [],
        public ?Retention $retention = null,
        public array $linkDomains = [],
    ) {}

    public function isEmpty(): bool
    {
        return $this->tiers === [] && $this->providers === [] && ! $this->retention instanceof Retention && $this->linkDomains === [];
    }
}
