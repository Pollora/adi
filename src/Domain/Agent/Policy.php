<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Agent;

use Pollora\Adi\Domain\Tool\ToolDefinition;
use Pollora\Adi\Domain\Tool\ToolEffect;

/**
 * The rules an agent acts under.
 */
final readonly class Policy
{
    /**
     * @param  list<string>  $approvalFor  Abilities that wait for a human whatever their effect.
     */
    public function __construct(
        public ApprovalRequirement $approval = ApprovalRequirement::Minimum,
        public array $approvalFor = [],
        public SecurityMode $securityMode = SecurityMode::Standard,
        public bool $dryRun = false,
        public RunLimits $limits = new RunLimits,
    ) {}

    /**
     * Whether a human must decide before this tool runs.
     *
     * A destructive tool always asks, so does one that does not say what it does,
     * and one that writes what cannot be undone. No setting turns this off. A write
     * that publishes waits too: only its arguments tell, so PublicationCheck does.
     */
    public function requiresApproval(ToolDefinition $tool): bool
    {
        return match (true) {
            in_array($tool->ability, $this->approvalFor, true) => true,
            $tool->effect === ToolEffect::Destructive, $tool->effect === ToolEffect::Unknown => true,
            $tool->effect === ToolEffect::Writes => ! $tool->reversible || $this->approval === ApprovalRequirement::Writes,
            default => false,
        };
    }
}
