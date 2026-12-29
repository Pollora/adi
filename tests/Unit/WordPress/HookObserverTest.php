<?php

declare(strict_types=1);

use Brain\Monkey;
use Brain\Monkey\Actions;
use Pollora\Adi\Domain\Run\RunEvent;
use Pollora\Adi\Domain\Run\RunEventType;
use Pollora\Adi\Infrastructure\WordPress\HookObserver;

beforeEach(fn () => Monkey\setUp());
afterEach(fn () => Monkey\tearDown());

it('publishes a fact as an action named after its type', function (): void {
    $event = new RunEvent('run-1', RunEventType::ApprovalRequested, new DateTimeImmutable);
    Actions\expectDone('pollora/adi/approval_requested')->once()->with($event);

    (new HookObserver)->notify($event);
});
