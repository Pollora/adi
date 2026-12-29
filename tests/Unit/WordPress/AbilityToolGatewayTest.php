<?php

declare(strict_types=1);

use Brain\Monkey;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Pollora\Adi\AgentBuilder;
use Pollora\Adi\AgentRegistry;
use Pollora\Adi\Domain\Agent\Trigger;
use Pollora\Adi\Domain\Run\IdempotencyKey;
use Pollora\Adi\Domain\Run\Run;
use Pollora\Adi\Domain\Tool\ToolCall;
use Pollora\Adi\Domain\Tool\ToolEffect;
use Pollora\Adi\Infrastructure\WordPress\AbilityToolGateway;
use Pollora\Adi\Tests\Fixtures\ChangesetsInMemory;

require_once __DIR__.'/../../Fixtures/wordpress.php';

const AGENT_USER = 40;

const PERSON = 7;

function adiRun(?int $initiatedBy = null, string $agent = 'writer'): Run
{
    return Run::queue('run-1', $agent, Trigger::manual(), IdempotencyKey::for($agent, Trigger::manual()), new DateTimeImmutable, initiatedBy: $initiatedBy);
}

beforeEach(function (): void {
    Monkey\setUp();

    $this->abilities = [
        'site/read' => new WP_Ability(meta: ['annotations' => ['readonly' => true]]),
        'site/write' => new WP_Ability(schema: ['type' => 'object'], meta: ['annotations' => ['readonly' => false, 'destructive' => false]]),
        'site/secret' => new WP_Ability,
    ];
    $this->user = 3;
    $this->switches = [];

    Functions\when('wp_get_wp_version')->justReturn('7.2');
    Functions\when('wp_has_ability')->alias(fn (string $name): bool => isset($this->abilities[$name]));
    Functions\when('wp_get_ability')->alias(fn (string $name): WP_Ability => $this->abilities[$name]);
    Functions\when('get_current_user_id')->alias(fn (): int => $this->user);
    Functions\when('wp_set_current_user')->alias(function (int $id): void {
        $this->user = $id;
        $this->switches[] = $id;
    });
    Functions\when('get_option')->justReturn(AGENT_USER);
    Functions\when('get_user_meta')->justReturn('writer');
    Functions\when('wp_json_encode')->alias(static fn (mixed $value): string|false => json_encode($value));

    $agents = new AgentRegistry;
    $agents->add((new AgentBuilder('writer'))->uses('site/read', 'site/write', 'site/missing')->instructions('Write.'));
    $this->gateway = new AbilityToolGateway($agents, maxResultBytes: 60, changesets: new ChangesetsInMemory);
});

afterEach(function (): void {
    Monkey\tearDown();
});

it('describes the registered abilities with their effect, and leaves the others out', function (): void {
    $tools = $this->gateway->describe(['site/read', 'site/write', 'site/secret', 'site/missing']);

    expect(array_map(static fn ($tool): array => [$tool->ability, $tool->effect], $tools))->toBe([
        ['site/read', ToolEffect::Reads],
        ['site/write', ToolEffect::Writes],
        ['site/secret', ToolEffect::Unknown],
    ])->and($tools[1]->inputSchema)->toBe(['type' => 'object']);
});

it('runs an ability as the agent user, then gives the request back its user', function (): void {
    $result = $this->gateway->execute(new ToolCall('1', 'site/write', ['title' => 'A']), adiRun());

    expect($result->content)->toBe('done')
        ->and($this->abilities['site/write']->executions)->toBe([[AGENT_USER, ['title' => 'A']]])
        ->and($this->user)->toBe(3);
});

it('sends no input to an ability that declares none', function (): void {
    $this->gateway->execute(new ToolCall('1', 'site/read'), adiRun());

    expect($this->abilities['site/read']->executions)->toBe([[AGENT_USER, null]]);
});

it('refuses an ability the agent does not declare, or that the site lacks', function (string $ability, string $reason, string $agent): void {
    $result = $this->gateway->execute(new ToolCall('1', $ability), adiRun(agent: $agent));

    expect($result->error)->toBe($reason)
        ->and($this->switches)->toBe([]);
})->with([
    'not declared' => ['site/secret', 'This agent may not use this ability.', 'writer'],
    'unknown agent' => ['site/read', 'This agent may not use this ability.', 'ghost'],
    'not registered' => ['site/missing', 'This ability is not available on this site.', 'writer'],
]);

it('does not run what the person who asked may not do', function (mixed $answer): void {
    $this->abilities['site/write']->permission = fn (): mixed => $this->user === PERSON ? $answer : true;

    $result = $this->gateway->execute(new ToolCall('1', 'site/write'), adiRun(PERSON));

    expect($result->error)->toBe('The person who asked for this run is not allowed to do this.')
        ->and($this->abilities['site/write']->executions)->toBe([])
        ->and($this->user)->toBe(3);
})->with([[false], [new WP_Error('nope')], [null]]);

it('holds the agent user to the rights of the person while the ability runs', function (): void {
    $held = [];
    Filters\expectAdded('user_has_cap')->once()->whenHappen(function (Closure $ceiling) use (&$held): void {
        $held[] = $ceiling;
    });
    Filters\expectRemoved('user_has_cap')->once();
    Functions\when('user_can')->alias(static fn (int $user, string $capability, int ...$object): bool => $capability === 'edit_post' && $object === [5]);

    $this->gateway->execute(new ToolCall('1', 'site/write'), adiRun(PERSON));

    $ceiling = $held[0];
    $granted = ['edit_others_posts' => true];
    $agent = new WP_User(AGENT_USER);

    expect($ceiling($granted, ['edit_others_posts'], ['edit_post', AGENT_USER, 5], $agent))->toBe($granted)
        ->and($ceiling($granted, ['edit_others_posts'], ['edit_post', AGENT_USER, 6], $agent))->toBe(['edit_others_posts' => false])
        ->and($ceiling($granted, ['edit_others_posts'], ['delete_post', AGENT_USER, 5], $agent))->toBe(['edit_others_posts' => false])
        // Anyone else is left alone, the person included.
        ->and($ceiling($granted, ['edit_others_posts'], ['delete_post', PERSON, 5], new WP_User(PERSON)))->toBe($granted);
});

it('keeps the message of a failure to itself, except when core wrote it about the arguments', function (mixed $outcome, string $reason): void {
    $this->abilities['site/read']->run = static fn (): mixed => $outcome instanceof Throwable ? throw $outcome : $outcome;

    $result = $this->gateway->execute(new ToolCall('1', 'site/read'), adiRun());

    expect($result->error)->toBe($reason)
        ->and($this->user)->toBe(3);
})->with([
    'bad input' => [new WP_Error('ability_invalid_input', 'title is required.'), 'title is required.'],
    'refused' => [new WP_Error('ability_invalid_permissions', 'x'), 'The agent user is not allowed to do this.'],
    'own error' => [new WP_Error('db_error', 'password=hunter2'), 'The ability failed (db_error).'],
    'exception' => [new RuntimeException('password=hunter2'), 'The ability stopped on an error.'],
    'not JSON' => ["\xB1\x31", 'The ability returned something that cannot be read.'],
]);

it('gives the model plain data, and cuts what is too long without breaking a character', function (): void {
    $this->abilities['site/read']->run = static fn (): object => (object) ['a' => 1];

    expect($this->gateway->execute(new ToolCall('1', 'site/read'), adiRun())->content)->toBe(['a' => 1]);

    $this->abilities['site/read']->run = static fn (): string => str_repeat('a', 58).'éé';
    $cut = $this->gateway->execute(new ToolCall('1', 'site/read'), adiRun())->content;

    expect($cut['truncated'])->toBeTrue()
        ->and(mb_check_encoding($cut['partial'], 'UTF-8'))->toBeTrue()
        ->and(strlen($cut['partial']))->toBeLessThanOrEqual(60);
});

it('returns a failure when the agent user cannot be made, and runs nothing', function (): void {
    Functions\when('get_option')->justReturn(0);
    Functions\when('get_role')->justReturn(new stdClass);
    Functions\when('username_exists')->justReturn(false);
    Functions\when('wp_insert_user')->justReturn(new WP_Error('existing_user_login', 'Taken.'));
    Functions\when('wp_generate_password')->justReturn('x');

    $result = $this->gateway->execute(new ToolCall('1', 'site/write', ['title' => 'A']), adiRun());

    expect($result->error)->toBe('This site has no user to run the ability as.')
        ->and($this->abilities['site/write']->executions)->toBe([])
        ->and($this->user)->toBe(3);
});
