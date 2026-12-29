<?php

declare(strict_types=1);

use Brain\Monkey;
use Brain\Monkey\Functions;
use Pollora\Adi\AgentBuilder;
use Pollora\Adi\AgentRegistry;
use Pollora\Adi\Domain\Agent\Trigger;
use Pollora\Adi\Domain\Change\ChangeStatus;
use Pollora\Adi\Domain\Run\IdempotencyKey;
use Pollora\Adi\Domain\Run\Run;
use Pollora\Adi\Domain\Tool\ToolCall;
use Pollora\Adi\Domain\Tool\ToolResult;
use Pollora\Adi\Infrastructure\WordPress\AbilityToolGateway;
use Pollora\Adi\Tests\Fixtures\ChangesetsInMemory;
use Pollora\Adi\Tests\Fixtures\PendingChangesetsInMemory;

require_once __DIR__.'/../../Fixtures/wordpress.php';

beforeEach(function (): void {
    Monkey\setUp();

    $this->ability = new class(meta: ['annotations' => ['readonly' => false, 'destructive' => false]]) extends WP_Ability
    {
        public Closure $plan;

        public bool $restorable = true;

        public function validate_input(mixed $input = null): bool
        {
            return true;
        }

        public function preview(mixed $input): mixed
        {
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

        public function restore(string $type, string $id, ?array $before): bool
        {
            return true;
        }

        public function restorable(): bool
        {
            return $this->restorable;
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

    $this->agents = new AgentRegistry;
    $this->agents->add((new AgentBuilder('writer'))->uses('site/write')->instructions('Write.'));
    $this->store = new PendingChangesetsInMemory;
    $this->run = Run::queue('run-1', 'writer', Trigger::manual(), IdempotencyKey::for('writer', Trigger::manual()), new DateTimeImmutable, dryRun: true);
    $this->simulate = fn (): ToolResult => (new AbilityToolGateway($this->agents, changesets: $this->store))
        ->simulate(new ToolCall('1', 'site/write', ['title' => 'A'], position: 1, index: 0), $this->run);

    /** A preview that changes these objects. */
    $this->changing = function (array ...$changes): void {
        $this->ability->plan = static fn (): array => $changes;
    };
});

afterEach(function (): void {
    Monkey\tearDown();
});

function postChange(?string $id, ?array $before, ?array $after, bool $reversible = true): array
{
    return ['type' => 'post', 'id' => $id, 'before' => $before, 'after' => $after, 'reversible' => $reversible];
}

it('keeps what a call would change as pending, without running the ability', function (): void {
    ($this->changing)(postChange('7', ['title' => 'Old'], ['title' => 'A']));

    $result = ($this->simulate)();

    expect($result->failed())->toBeFalse()
        ->and($result->content)->toBe(['dry_run' => true, 'done' => false, 'proposed' => true])
        ->and($this->store->changes)->toHaveCount(1)
        ->and($this->store->changes[0]->status)->toBe(ChangeStatus::Pending)
        ->and($this->store->changes[0]->arguments)->toBe(['title' => 'A'])
        ->and($this->ability->executions)->toBe([])
        ->and($this->user)->toBe(3);
});

it('tells the model that a creation gives no id', function (): void {
    ($this->changing)(postChange(null, null, ['title' => 'A']));

    expect(($this->simulate)()->content)->toHaveKey('note');
});

it('proposes nothing that could not be undone', function (Closure $arrange): void {
    ($this->changing)(postChange('7', ['title' => 'Old'], ['title' => 'A']));
    $arrange->call($this);

    expect(($this->simulate)()->error)->toContain('cannot be simulated')
        ->and($this->store->changes)->toBe([])
        ->and($this->ability->executions)->toBe([]);
})->with([
    'no restore' => [function (): void {
        $this->ability->restorable = false;
    }],
    'one change for good' => [function (): void {
        ($this->changing)(postChange('7', ['a' => 1], ['a' => 2]), postChange('8', ['a' => 1], null, false));
    }],
]);

it('proposes nothing when the ability is refused or does not answer as asked', function (Closure $arrange, string $error): void {
    ($this->changing)(postChange('7', ['title' => 'Old'], ['title' => 'A']));
    $arrange->call($this);

    expect(($this->simulate)()->error)->toContain($error)
        ->and($this->store->changes)->toBe([]);
})->with([
    'refused' => [function (): void {
        $this->ability->permission = static fn (): bool => false;
    }, 'not allowed'],
    'unreadable' => [function (): void {
        $this->ability->plan = static fn (): string => 'nonsense';
    }, 'could not say'],
    'error' => [function (): void {
        $this->ability->plan = static fn (): WP_Error => new WP_Error('no', 'No such post.');
    }, 'failed (no)'],
    'thrown' => [function (): void {
        $this->ability->plan = static fn (): never => throw new RuntimeException('secret');
    }, 'stopped on an error'],
    'not declared' => [function (): void {
        $this->run = Run::queue('run-1', 'gone', Trigger::manual(), IdempotencyKey::for('gone', Trigger::manual()), new DateTimeImmutable);
    }, 'may not use'],
]);

it('refuses a call that changes what an earlier one already proposes to change', function (array $first, array $second): void {
    ($this->changing)($first);
    ($this->simulate)();
    ($this->changing)($second);

    expect(($this->simulate)()->error)->toContain('not written yet')
        ->and($this->store->changes)->toHaveCount(1);
})->with([
    'same field' => [postChange('7', ['title' => 'Old'], ['title' => 'A']), postChange('7', ['title' => 'Old'], ['title' => 'B'])],
    'publication after an edit' => [postChange('7', ['title' => 'Old'], ['title' => 'A']), postChange('7', ['post_status' => 'draft'], ['post_status' => 'publish'])],
    'status after an edit' => [postChange('7', ['title' => 'Old'], ['title' => 'A']), postChange('7', ['status' => 'draft'], ['status' => 'publish'])],
    'removal after' => [postChange('7', ['title' => 'Old'], ['title' => 'A']), postChange('7', ['title' => 'Old'], null)],
    'removal before' => [postChange('7', ['title' => 'Old'], null), postChange('7', ['status' => 'draft'], ['status' => 'trash'])],
]);

it('takes two calls that do not touch the same thing', function (array $second): void {
    ($this->changing)(postChange('7', ['title' => 'Old'], ['title' => 'A']));
    ($this->simulate)();
    ($this->changing)($second);

    expect(($this->simulate)()->failed())->toBeFalse()
        ->and($this->store->changes)->toHaveCount(2);
})->with([
    'another field' => [postChange('7', ['excerpt' => ''], ['excerpt' => 'B'])],
    'another post' => [postChange('8', ['title' => 'Old'], ['title' => 'B'])],
    'a creation' => [postChange(null, null, ['title' => 'B'])],
]);

it('leaves nothing to apply when only part of a call could be written down', function (): void {
    ($this->changing)(postChange('7', ['a' => 1], ['a' => 2]), postChange('8', ['a' => 1], ['a' => 2]));
    $this->store->room = 1;

    expect(($this->simulate)()->failed())->toBeTrue()
        ->and($this->store->discarded)->toBe([0]);
});

it('proposes nothing where changes cannot be kept', function (): void {
    ($this->changing)(postChange('7', ['a' => 1], ['a' => 2]));
    $this->store = new ChangesetsInMemory;

    expect(($this->simulate)()->error)->toContain('cannot keep')
        ->and($this->ability->executions)->toBe([]);
});

it('makes nothing of what another process took', function (): void {
    ($this->changing)(postChange('7', ['title' => 'Old'], ['title' => 'A']));
    ($this->simulate)();
    $this->store->claimable = false;

    $result = (new AbilityToolGateway($this->agents, changesets: $this->store))
        ->apply(new ToolCall('1', 'site/write', ['title' => 'A'], position: 1, index: 0), $this->run, $this->store->changes);

    expect($result->error)->toContain('no longer waiting')
        ->and($this->ability->executions)->toBe([]);
});
