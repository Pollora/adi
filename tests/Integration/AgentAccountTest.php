<?php

declare(strict_types=1);

use Pollora\Adi\Infrastructure\WordPress\AgentAccount;

it('gives each agent its own user, with rights the others do not get', function (): void {
    $account = new AgentAccount;
    $account->register();
    [$first, $second] = ['it-'.bin2hex(random_bytes(4)), 'it-'.bin2hex(random_bytes(4))];

    $writer = $account->id($first);
    $reader = $account->id($second);
    get_userdata($writer)->add_cap('edit_posts');

    expect($reader)->not->toBe($writer)
        ->and($account->id($first))->toBe($writer)
        ->and(user_can($writer, 'edit_posts'))->toBeTrue()
        ->and(user_can($reader, 'edit_posts'))->toBeFalse()
        ->and(wp_authenticate_username_password(null, "adi-{$first}", 'guess'))->toBeInstanceOf(WP_Error::class)
        ->and(wp_is_application_passwords_available_for_user($writer))->toBeFalse()
        ->and(apply_filters('allow_password_reset', true, $writer))->toBeFalse();
});
