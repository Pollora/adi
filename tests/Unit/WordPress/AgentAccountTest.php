<?php

declare(strict_types=1);

use Brain\Monkey;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Pollora\Adi\Domain\Exception\AgentAccountException;
use Pollora\Adi\Infrastructure\WordPress\AgentAccount;

require_once __DIR__.'/../../Fixtures/wordpress.php';

beforeEach(function (): void {
    Monkey\setUp();

    $this->siteOptions = [];
    $this->agents = [];
    $this->taken = [];
    $this->created = [];
    $this->insert = fn (array $user): int => 40;

    Functions\when('get_option')->alias(fn (string $name, mixed $default = false): mixed => $this->siteOptions[$name] ?? $default);
    Functions\when('update_option')->alias(function (string $name, mixed $value): void {
        $this->siteOptions[$name] = $value;
    });
    Functions\when('get_user_meta')->alias(fn (int $id): string => in_array($id, $this->agents, true) ? '1' : '');
    Functions\when('update_user_meta')->alias(function (int $id): void {
        $this->agents[] = $id;
    });
    Functions\when('get_role')->justReturn(null);
    Functions\expect('add_role')->zeroOrMoreTimes();
    Functions\when('username_exists')->alias(fn (string $login): int|false => in_array($login, $this->taken, true) ? 9 : false);
    Functions\when('wp_generate_password')->alias(static fn (int $length): string => str_repeat('X', $length));
    Functions\when('wp_insert_user')->alias(function (array $user): mixed {
        $this->created[] = $user;

        return ($this->insert)($user);
    });
});

afterEach(function (): void {
    Monkey\tearDown();
});

it('creates the agent user once, unable to receive mail', function (): void {
    $account = new AgentAccount;

    expect($account->id())->toBe(40)
        ->and($account->id())->toBe(40)
        ->and($this->created)->toHaveCount(1)
        ->and($this->created[0])->toMatchArray(['user_login' => 'adi-agent', 'user_email' => 'adi-agent@adi.invalid', 'role' => 'adi_agent'])
        ->and(strlen($this->created[0]['user_pass']))->toBe(64);
});

it('never adopts an account that only has the name', function (): void {
    $this->taken = ['adi-agent'];

    (new AgentAccount)->id();

    expect($this->created[0]['user_login'])->toBe('adi-agent-xxxxxx');
});

it('does not trust a stored id that is not marked as an agent', function (): void {
    $this->siteOptions['pollora_adi_agent_user'] = 1;

    expect((new AgentAccount)->id())->toBe(40);
});

it('takes the user a concurrent first run just made, or says why there is none', function (): void {
    $this->insert = function (): WP_Error {
        $this->siteOptions['pollora_adi_agent_user'] = 41;
        $this->agents[] = 41;

        return new WP_Error('existing_user_login', 'Taken.');
    };

    expect((new AgentAccount)->id())->toBe(41);

    $this->siteOptions = [];
    $this->insert = static fn (): WP_Error => new WP_Error('x', 'Read only.');

    expect(fn () => (new AgentAccount)->id())->toThrow(AgentAccountException::class, 'Read only.');
});

it('closes sign-in, password reset and application passwords to the agent user only', function (): void {
    $this->agents = [40];
    $hooks = [];

    foreach (['wp_authenticate_user', 'allow_password_reset', 'wp_is_application_passwords_available_for_user'] as $hook) {
        Filters\expectAdded($hook)->once()->whenHappen(function (Closure $callback) use (&$hooks, $hook): void {
            $hooks[$hook] = $callback;
        });
    }

    (new AgentAccount)->register();

    $agent = new WP_User(40);
    $person = new WP_User(7);
    $refused = new WP_Error('wrong', 'Wrong.');

    expect($hooks['wp_authenticate_user']($agent))->toBeInstanceOf(WP_Error::class)
        ->and($hooks['wp_authenticate_user']($person))->toBe($person)
        ->and($hooks['wp_authenticate_user']($refused))->toBe($refused)
        ->and($hooks['allow_password_reset'](true, 40))->toBeFalse()
        ->and($hooks['allow_password_reset'](true, 7))->toBeTrue()
        ->and($hooks['wp_is_application_passwords_available_for_user'](true, $agent))->toBeFalse()
        ->and($hooks['wp_is_application_passwords_available_for_user'](true, $person))->toBeTrue();
});
