<?php

declare(strict_types=1);

namespace Pollora\Adi\Application;

use Pollora\Adi\Domain\Agent\AdminField;
use Pollora\Adi\Domain\Agent\AgentDefinition;
use Pollora\Adi\Domain\Agent\ApprovalRequirement;
use Pollora\Adi\Domain\Agent\Trigger;
use Pollora\Adi\Domain\Agent\TriggerType;
use Pollora\Adi\Domain\Money;

/**
 * Writes an agent of the admin as the PHP that declares it, to be kept in the
 * repository of the site. Everything that was typed is written as a string literal.
 */
final class ExportAgent
{
    /**
     * @param  list<string>  $capabilities  The rights its user needs, said in a comment.
     */
    public static function php(AgentDefinition $agent, array $capabilities = []): string
    {
        $lines = [
            sprintf('Adi::agent(%s)', self::text($agent->id)),
            sprintf('    ->label(%s)', self::text($agent->label)),
            sprintf('    ->instructions(%s)', self::text($agent->instructions)),
            sprintf('    ->uses(%s)', implode(', ', array_map(self::text(...), $agent->abilities))),
            sprintf('    ->profile(ModelTier::%s, DataSensitivity::%s)', $agent->profile->tier->name, $agent->profile->sensitivity->name),
        ];

        $budget = array_filter([
            'perRun' => self::amount($agent->budget->perRun),
            'perMonth' => self::amount($agent->budget->perMonth),
        ], is_string(...));

        if ($budget !== []) {
            $lines[] = sprintf('    ->budget(%s)', implode(', ', array_map(static fn (string $name, string $amount): string => $name.': '.$amount, array_keys($budget), $budget)));
        }

        if ($agent->policy->approval === ApprovalRequirement::Writes) {
            $lines[] = '    ->requiresApproval()';
        }

        if ($agent->adminEditable !== []) {
            $lines[] = sprintf('    ->adminEditable(%s)', implode(', ', array_map(static fn (AdminField $field): string => 'AdminField::'.$field->name, $agent->adminEditable)));
        }

        if ($agent->triggers !== []) {
            $lines[] = sprintf('    ->on(%s)', implode(', ', array_map(self::trigger(...), $agent->triggers)));
        }

        $rights = array_filter($capabilities, static fn (string $one): bool => preg_match('/^[A-Za-z0-9_-]+\z/', $one) === 1);
        $comment = $rights === [] ? '' : sprintf("// The user of this agent needs: %s.\n", implode(', ', $rights));

        return "<?php\n\n"
            ."use Pollora\\Adi\\Adi;\n"
            ."use Pollora\\Adi\\Domain\\Agent\\AdminField;\n"
            ."use Pollora\\Adi\\Domain\\Agent\\DataSensitivity;\n"
            ."use Pollora\\Adi\\Domain\\Agent\\ModelTier;\n"
            ."use Pollora\\Adi\\Domain\\Agent\\Trigger;\n\n"
            .$comment
            ."add_action('init', static function (): void {\n    "
            .implode("\n    ", $lines)
            .";\n});\n";
    }

    private static function text(string $value): string
    {
        return var_export($value, true);
    }

    private static function amount(?Money $money): ?string
    {
        return $money instanceof Money ? var_export($money->micros / 1_000_000, true) : null;
    }

    private static function trigger(Trigger $trigger): string
    {
        return match ($trigger->type) {
            TriggerType::Manual => 'Trigger::manual()',
            TriggerType::Action => sprintf('Trigger::action(%s, %s)', self::text($trigger->name), self::text($trigger->when)),
            default => sprintf('Trigger::%s(%s)', $trigger->type->value, self::text($trigger->name)),
        };
    }
}
