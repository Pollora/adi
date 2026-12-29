<?php

declare(strict_types=1);

use Pollora\Adi\AgentRegistry;
use Pollora\Adi\Attributes\Agent;
use Pollora\Adi\Attributes\OnAction;
use Pollora\Adi\Attributes\OnCommand;
use Pollora\Adi\Attributes\OnSchedule;
use Pollora\Adi\BaseAgent;
use Pollora\Adi\Domain\Agent\Trigger;

#[Agent('triggered')]
#[OnAction('transition_post_status', when: 'publish')]
#[OnAction('save_post')]
#[OnSchedule('daily')]
#[OnCommand]
final class TriggeredAgent extends BaseAgent
{
    public function instructions(): string
    {
        throw new RuntimeException('Reading triggers renders nothing.');
    }
}

it('reads what starts an agent without rendering its instructions', function (): void {
    $agents = new AgentRegistry;
    $agents->addClass(TriggeredAgent::class);

    expect($agents->triggersOf('triggered'))->toEqual([
        Trigger::action('transition_post_status', 'publish'),
        Trigger::action('save_post'),
        Trigger::schedule('daily'),
        Trigger::command('run'),
    ]);
});
