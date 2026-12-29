<?php

declare(strict_types=1);

use Pollora\Adi\Domain\Access\Capability;
use Pollora\Adi\Infrastructure\WordPress\AgentAccount;
use Pollora\Adi\Infrastructure\WordPress\Capabilities;

beforeEach(function (): void {
    (new Capabilities)->uninstall();
    (new Capabilities)->install();
    (new AgentAccount)->register();

    $this->users = [];
    $this->user = function (string $role): int {
        $login = 'it-'.bin2hex(random_bytes(6));

        return $this->users[] = (int) wp_insert_user(['user_login' => $login, 'user_pass' => wp_generate_password(32), 'role' => $role]);
    };
});

afterEach(function (): void {
    require_once ABSPATH.'wp-admin/includes/user.php';
    array_map(wp_delete_user(...), $this->users);

    (new Capabilities)->uninstall();
    (new Capabilities)->install();
});

it('gives each role its rights', function (string $role, array $expected): void {
    $user = ($this->user)($role);
    $held = array_values(array_filter(Capability::cases(), static fn (Capability $capability): bool => (new AgentAccount)->may($user, $capability)));

    expect(array_column($held, 'value'))->toBe($expected);
})->with([
    'administrator' => ['administrator', ['adi_view', 'adi_run_tasks', 'adi_approve', 'adi_manage_agents', 'adi_manage_budgets', 'adi_kill_switch']],
    'editor' => ['editor', ['adi_view', 'adi_run_tasks', 'adi_approve']],
    'author' => ['author', []],
    'subscriber' => ['subscriber', []],
]);

it('does not give back a right the site took away', function (): void {
    get_role('editor')?->remove_cap('adi_approve');

    (new Capabilities)->install();

    expect((new AgentAccount)->mayApprove(($this->user)('editor')))->toBeFalse();
});

it('removes every right when uninstalled', function (): void {
    (new Capabilities)->uninstall();

    expect(get_role('administrator')?->has_cap('adi_view'))->toBeFalse()
        ->and(get_role('editor')?->has_cap('adi_approve'))->toBeFalse();
});

it('gives an agent account no right on agents, even as an administrator', function (): void {
    $agent = (new AgentAccount)->id('it-'.bin2hex(random_bytes(6)));
    $this->users[] = $agent;
    get_userdata($agent)->add_role('administrator');

    expect(user_can($agent, 'manage_options'))->toBeTrue()
        ->and(user_can($agent, 'adi_approve'))->toBeFalse()
        ->and(user_can($agent, 'adi_manage_agents'))->toBeFalse()
        ->and((new AgentAccount)->mayApprove($agent))->toBeFalse();
});
