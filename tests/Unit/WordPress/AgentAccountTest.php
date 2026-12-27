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
    Functions\when('get_user_meta')->alias(fn (int $id): string => $this->agents[$id] ?? '');
    Functions\when('update_user_meta')->alias(function (int $id, string $key, string $agent): void {
        $this->agents[$id] = $agent;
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

it('creates the user of an agent once, unable to receive mail', function (): void {
    $account = new AgentAccount;

    expect($account->id('writer'))->toBe(40)
        ->and($account->id('writer'))->toBe(40)
        ->and($this->created)->toHaveCount(1)
        ->and($this->created[0])->toMatchArray(['user_login' => 'adi-writer', 'user_email' => 'adi-writer@adi.invalid', 'role' => 'adi_agent'])
        ->and(strlen($this->created[0]['user_pass']))->toBe(64);
});

it('never adopts an account that only has the name', function (): void {
    $this->taken = ['adi-writer'];

    (new AgentAccount)->id('writer');

    expect($this->created[0]['user_login'])->toBe('adi-writer-xxxxxx');
});

it('does not trust a stored id that is not marked as an agent', function (): void {
    $this->siteOptions['pollora_adi_agent_user_writer'] = 1;

    expect((new AgentAccount)->id('writer'))->toBe(40);
});

it('gives each agent its own user, never the one of another', function (): void {
    $next = 40;
    $this->insert = function () use (&$next): int {
        return $next++;
    };
    $account = new AgentAccount;
    $writer = $account->id('writer');
    // A stored id that belongs to another agent is not taken over.
    $this->siteOptions['pollora_adi_agent_user_editor'] = $writer;

    expect($account->id('editor'))->not->toBe($writer)
        ->and($this->agents)->toBe([40 => 'writer', 41 => 'editor']);
});

it('keeps the login within what WordPress accepts', function (): void {
    (new AgentAccount)->id(str_repeat('a', 80));

    expect(strlen($this->created[0]['user_login']))->toBe(50);
});

it('takes the user a concurrent first run just made, or says why there is none', function (): void {
    $this->insert = function (): WP_Error {
        $this->siteOptions['pollora_adi_agent_user_writer'] = 41;
        $this->agents[41] = 'writer';

        return new WP_Error('existing_user_login', 'Taken.');
    };

    expect((new AgentAccount)->id('writer'))->toBe(41);

    $this->siteOptions = [];
    $this->insert = static fn (): WP_Error => new WP_Error('x', 'Read only.');

    expect(fn () => (new AgentAccount)->id('writer'))->toThrow(AgentAccountException::class, 'Read only.');
});

it('closes sign-in, password reset and application passwords to the agent user only', function (): void {
    $this->agents = [40 => 'writer'];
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
