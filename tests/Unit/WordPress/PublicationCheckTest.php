<?php

declare(strict_types=1);

use Brain\Monkey;
use Brain\Monkey\Functions;
use Pollora\Adi\AgentBuilder;
use Pollora\Adi\AgentRegistry;
use Pollora\Adi\Domain\Agent\Trigger;
use Pollora\Adi\Domain\Run\IdempotencyKey;
use Pollora\Adi\Domain\Run\Run;
use Pollora\Adi\Domain\Tool\ToolCall;
use Pollora\Adi\Infrastructure\WordPress\AbilityToolGateway;

require_once __DIR__.'/../../Fixtures/wordpress.php';

beforeEach(function (): void {
    Monkey\setUp();

    $this->ability = new class(meta: ['annotations' => ['readonly' => false, 'destructive' => false]]) extends WP_Ability
    {
        public Closure $plan;

        /** @var list<int> */
        public array $previewedBy = [];

        public function validate_input(mixed $input = null): bool
        {
            return true;
        }

        public function preview(mixed $input): mixed
        {
            $this->previewedBy[] = get_current_user_id();

            return ($this->plan)($input);
        }

        public function state(string $type, string $id, array $fields): ?array
        {
            return null;
        }

        public function createdId(mixed $result): ?string
        {
            return null;
        }
    };
    $this->user = 3;

    Functions\when('wp_get_wp_version')->justReturn('7.2');
    Functions\when('wp_has_ability')->justReturn(true);
    Functions\when('wp_get_ability')->alias(fn (): WP_Ability => $this->ability);
    Functions\when('get_current_user_id')->alias(fn (): int => $this->user);
    Functions\when('wp_set_current_user')->alias(function (int $id): void {
        $this->user = $id;
    });
    Functions\when('get_option')->justReturn(40);
    Functions\when('get_user_meta')->justReturn('writer');

    $agents = new AgentRegistry;
    $agents->add((new AgentBuilder('writer'))->uses('site/create')->instructions('Write.'));
    $this->gateway = new AbilityToolGateway($agents);
    $this->publishes = fn (): bool => $this->gateway->publishes(
        new ToolCall('1', 'site/create', ['title' => 'A']),
        Run::queue('run-1', 'writer', Trigger::manual(), IdempotencyKey::for('writer', Trigger::manual()), new DateTimeImmutable),
    );
    $this->creating = function (array $after): void {
        $this->ability->plan = static fn (): array => [['type' => 'post', 'id' => null, 'before' => null, 'after' => $after]];
    };
});

afterEach(function (): void {
    Monkey\tearDown();
});

it('takes a status a visitor could see for a publication', function (string $field, mixed $status): void {
    ($this->creating)([$field => $status]);

    expect(($this->publishes)())->toBeTrue()
        ->and($this->ability->previewedBy)->toBe([40])
        ->and($this->user)->toBe(3)
        ->and($this->ability->executions)->toBe([]);
})->with(['post_status', 'status'])->with(['publish', 'future', 'private', 'a-custom-one', true]);

it('takes a hidden status, or none, for no publication', function (array $after): void {
    ($this->creating)($after);

    expect(($this->publishes)())->toBeFalse();
})->with([
    'draft' => [['post_status' => 'draft']],
    'pending' => [['post_status' => 'pending']],
    'empty' => [['post_status' => '']],
    'upload' => [['post_type' => 'attachment']],
    'term' => [['name' => 'News']],
]);

it('asks when it cannot tell: the preview threw, or cannot be read', function (Closure $plan): void {
    $this->ability->plan = $plan;

    expect(($this->publishes)())->toBeTrue()->and($this->user)->toBe(3);
})->with([
    'threw' => [static fn (): Closure => static fn (): never => throw new RuntimeException('no')],
    'unreadable' => [static fn (): Closure => static fn (): string => 'nonsense'],
]);

it('does not ask about a call that would be refused', function (): void {
    ($this->creating)(['post_status' => 'publish']);
    $this->ability->permission = static fn (): bool => false;

    expect(($this->publishes)())->toBeFalse()->and($this->ability->previewedBy)->toBe([]);
});
