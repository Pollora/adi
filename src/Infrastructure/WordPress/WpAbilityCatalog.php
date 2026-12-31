<?php

declare(strict_types=1);

namespace Pollora\Adi\Infrastructure\WordPress;

use Pollora\Adi\Domain\Agent\AgentDefinition;
use Pollora\Adi\Domain\Port\AbilityCatalog;
use Pollora\Adi\Domain\Tool\OfferedAbility;
use WP_Ability;

/**
 * The abilities registered with `available_to_admin` in their meta. Their
 * `agent_capabilities` meta lists the rights the user of an agent needs to use one:
 *
 *     'meta' => ['available_to_admin' => true, 'agent_capabilities' => ['edit_posts']]
 */
final class WpAbilityCatalog implements AbilityCatalog
{
    public static function isOffered(WP_Ability $ability): bool
    {
        // adi's own start agents: no agent is ever given one.
        return ! str_starts_with($ability->get_name(), AgentDefinition::OWN_ABILITIES)
            && ($ability->get_meta()['available_to_admin'] ?? false) === true;
    }

    /**
     * {@inheritDoc}
     */
    public function offered(): array
    {
        $offered = [];

        foreach (wp_get_abilities() as $ability) {
            if (! self::isOffered($ability)) {
                continue;
            }

            $meta = $ability->get_meta();
            $offered[] = new OfferedAbility(
                $ability->get_name(),
                $ability->get_label(),
                $ability->get_description(),
                (((array) ($meta['annotations'] ?? []))['readonly'] ?? null) !== true,
                array_values(array_filter((array) ($meta['agent_capabilities'] ?? []), is_string(...))),
            );
        }

        return $offered;
    }
}
