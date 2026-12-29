<?php

declare(strict_types=1);

use Pollora\Adi\Domain\Agent\ApprovalRequirement;
use Pollora\Adi\Domain\Agent\Policy;
use Pollora\Adi\Domain\Tool\ToolDefinition;
use Pollora\Adi\Domain\Tool\ToolEffect;

it('asks a human according to what the tool does', function (ApprovalRequirement $approval, ToolEffect $effect, bool $asks): void {
    $policy = new Policy($approval);

    expect($policy->requiresApproval(new ToolDefinition('acme/tool', 'A tool.', effect: $effect)))->toBe($asks);
})->with([
    [ApprovalRequirement::Minimum, ToolEffect::Reads, false],
    [ApprovalRequirement::Minimum, ToolEffect::Writes, false],
    [ApprovalRequirement::Minimum, ToolEffect::Destructive, true],
    [ApprovalRequirement::Minimum, ToolEffect::Unknown, true],
    [ApprovalRequirement::Writes, ToolEffect::Reads, false],
    [ApprovalRequirement::Writes, ToolEffect::Writes, true],
    [ApprovalRequirement::Writes, ToolEffect::Destructive, true],
    [ApprovalRequirement::Writes, ToolEffect::Unknown, true],
]);

it('asks for a listed ability even when it only reads', function (): void {
    $policy = new Policy(approvalFor: ['core/read-users']);

    expect($policy->requiresApproval(new ToolDefinition('core/read-users', 'Read users.', effect: ToolEffect::Reads)))->toBeTrue();
});

it('asks before a write that cannot be undone, whatever the policy', function (): void {
    $tool = new ToolDefinition('acme/send', 'Send.', effect: ToolEffect::Writes, reversible: false);

    expect((new Policy)->requiresApproval($tool))->toBeTrue();
});
