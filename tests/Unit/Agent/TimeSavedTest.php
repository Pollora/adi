<?php

declare(strict_types=1);

use Pollora\Adi\AgentBuilder;
use Pollora\Adi\Domain\Agent\AdminField;
use Pollora\Adi\Domain\Agent\AgentSettings;
use Pollora\Adi\Domain\Exception\InvalidAgentDefinitionException;

it('keeps the declared time saved once the admin changed the agent', function (): void {
    $agent = (new AgentBuilder('writer'))->instructions('Write.')->timeSaved(5)->adminEditable(AdminField::Enabled)->build();

    expect((new AgentSettings(enabled: false))->apply($agent)->minutesSaved)->toBe(5);
});

it('refuses a time saved of nothing', function (): void {
    (new AgentBuilder('writer'))->instructions('Write.')->timeSaved(0)->build();
})->throws(InvalidAgentDefinitionException::class);
