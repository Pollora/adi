<?php

declare(strict_types=1);

namespace Pollora\Adi\Tests\Fixtures\Agents;

use Pollora\Adi\AgentBuilder;
use Pollora\Adi\Attributes\AdminEditable;
use Pollora\Adi\Attributes\Agent;
use Pollora\Adi\Attributes\Budget;
use Pollora\Adi\Attributes\Output;
use Pollora\Adi\Attributes\Profile;
use Pollora\Adi\Attributes\RequiresApproval;
use Pollora\Adi\Attributes\Security;
use Pollora\Adi\Attributes\Uses;
use Pollora\Adi\BaseAgent;
use Pollora\Adi\Domain\Agent\AdminField;
use Pollora\Adi\Domain\Agent\DataSensitivity;
use Pollora\Adi\Domain\Agent\ModelTier;
use Pollora\Adi\Domain\Agent\OnExceed;
use Pollora\Adi\Domain\Agent\SecurityMode;
use Pollora\Adi\Domain\Agent\Trigger;

/**
 * An agent that uses every attribute, and completes them in configure().
 */
#[Agent('seo-writer', label: 'SEO writer')]
#[Uses('core/read-content', 'pollora/update-post-meta')]
#[Profile(tier: ModelTier::Expert, sensitivity: DataSensitivity::Public, vision: true, minContextTokens: 8000, interactive: true)]
#[Budget(perRun: 0.10, perMonth: 15, onExceed: OnExceed::Downgrade)]
#[Security(SecurityMode::PlanThenExecute)]
#[RequiresApproval('pollora/update-post-meta')]
#[Output(SeoTitle::class)]
#[AdminEditable(AdminField::Enabled, AdminField::Budget)]
final class SeoWriter extends BaseAgent
{
    /** What the site would keep in an option. */
    public static float $monthlyBudget = 15;

    public function instructions(): string
    {
        return 'Write titles.';
    }

    public function configure(AgentBuilder $agent): void
    {
        $agent
            ->uses('core/read-terms')
            ->budget(perMonth: self::$monthlyBudget)
            ->limits(maxSteps: 5)
            ->on(Trigger::schedule('daily'));
    }
}
