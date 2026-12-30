<?php

declare(strict_types=1);

use Pollora\Adi\Application\UndoRun;
use Pollora\Adi\Domain\Agent\Trigger;
use Pollora\Adi\Domain\Change\ChangeStatus;
use Pollora\Adi\Domain\Change\Reversal;
use Pollora\Adi\Domain\Change\Unrestored;
use Pollora\Adi\Domain\Exception\ApprovalException;
use Pollora\Adi\Domain\Exception\ChangesetException;
use Pollora\Adi\Domain\Run\IdempotencyKey;
use Pollora\Adi\Domain\Run\Run;
use Pollora\Adi\Domain\Run\RunEventType;
use Pollora\Adi\Domain\Run\RunStatus;
use Pollora\Adi\Tests\Fixtures\RunDoubles;
use Pollora\Adi\Tests\Fixtures\UndoableChangesetsInMemory;

beforeEach(function (): void {
    $this->doubles = new RunDoubles;
    $this->site = new UndoableChangesetsInMemory;
    $this->doubles->add(Run::queue('run-1', 'writer', Trigger::manual(), IdempotencyKey::for('writer', Trigger::manual()), new DateTimeImmutable));

    $this->end = function (RunStatus $status = RunStatus::Completed): void {
        $running = $this->doubles->update($this->doubles->runs['run-1']->become(RunStatus::Running, new DateTimeImmutable));
        $this->doubles->update($running->become($status, new DateTimeImmutable));
    };
    $this->undo = fn (int $user = 9): Reversal => (new UndoRun($this->doubles, $this->doubles, $this->site, $this->site, $this->doubles))->undo('run-1', $user);
    $this->whys = static fn (array $unrestored): array => array_map(static fn (Unrestored $one): string => $one->objectId.': '.$one->why, $unrestored);
});

it('puts back what a run wrote, newest first', function (): void {
    $this->site->objects['post#7'] = ['title' => 'Old', 'status' => 'draft'];
    $this->site->wrote('post', '7', ['title' => 'Old'], ['title' => 'New']);
    $this->site->wrote('post', '7', ['title' => 'New', 'status' => 'draft'], ['title' => 'Newer', 'status' => 'publish']);
    $this->site->wrote('term', '3', null, ['name' => 'Made']);
    ($this->end)();

    $reversal = ($this->undo)();

    expect($reversal->complete())->toBeTrue()
        ->and($reversal->restored)->toBe(3)
        ->and($this->site->restores)->toBe(['term#3', 'post#7', 'post#7'])
        ->and($this->site->objects)->toBe(['post#7' => ['title' => 'Old', 'status' => 'draft']])
        ->and($this->doubles->journalled(RunEventType::ChangesetUndone))->toHaveCount(1);
});

it('writes nothing when anything moved since the run, and lists all of it', function (): void {
    $this->site->wrote('post', '7', ['title' => 'Old'], ['title' => 'New']);
    $this->site->wrote('post', '8', ['title' => 'Old'], ['title' => 'New']);
    $this->site->wrote('post', '9', null, ['title' => 'Made', 'post_status' => 'draft']);
    $this->site->wrote('post', '10', ['title' => 'Old'], ['title' => 'New']);
    $this->site->objects['post#7']['title'] = 'Edited by someone';
    $this->site->objects['post#9']['title'] = 'Edited by someone';
    ($this->end)();

    $reversal = ($this->undo)();

    expect($reversal->restored)->toBe(0)
        ->and($this->site->restores)->toBe([])
        ->and(($this->whys)($reversal->conflicts))->toBe(['9: It changed since the run.', '7: It changed since the run.'])
        ->and($this->site->status(4))->toBe(ChangeStatus::Applied)
        ->and($this->doubles->journalled(RunEventType::ChangesetUndone))->toBe([]);
});

it('sees a write somebody made between two writes of the run', function (): void {
    $this->site->wrote('post', '7', ['title' => 'Old'], ['title' => 'New']);
    // Someone set "Theirs", which the second write of the run then replaced.
    $this->site->wrote('post', '7', ['title' => 'Theirs'], ['title' => 'Newer']);
    ($this->end)();

    expect(($this->undo)()->conflicts)->toHaveCount(1)
        ->and($this->site->restores)->toBe([]);
});

it('leaves what cannot be undone, and what came before it on the same object', function (): void {
    $this->site->wrote('post', '7', ['title' => 'Old'], ['title' => 'New']);
    $this->site->wrote('post', '7', ['title' => 'New'], null, reversible: false);
    $this->site->wrote('post', '8', ['title' => 'Old'], ['title' => 'New']);
    ($this->end)();

    $reversal = ($this->undo)();

    expect($reversal->restored)->toBe(1)
        ->and($reversal->conflicts)->toBe([])
        ->and(($this->whys)($reversal->unrestored))->toBe(['7: It cannot be undone.', '7: A later change of it cannot be undone.']);
});

it('never removes anything once what was there before is erased', function (): void {
    $change = $this->site->wrote('post', '7', ['title' => 'Old'], ['title' => 'New']);
    $creation = $this->site->wrote('term', '3', null, ['name' => 'Made']);
    $this->site->erase($change);
    $this->site->erase($creation);
    ($this->end)();

    $reversal = ($this->undo)();

    expect($this->site->restores)->toBe([])
        ->and($this->site->objects)->toHaveKeys(['post#7', 'term#3'])
        ->and(($this->whys)($reversal->unrestored))->toBe(['3: What it held before is erased.', '7: What it held before is erased.']);
});

it('reports an object removed since as gone, not as a conflict', function (): void {
    $this->site->wrote('post', '7', ['title' => 'Old'], ['title' => 'New']);
    $this->site->wrote('post', '8', ['title' => 'Old'], ['title' => 'New']);
    unset($this->site->objects['post#7']);
    ($this->end)();

    $reversal = ($this->undo)();

    expect($reversal->restored)->toBe(1)
        ->and(($this->whys)($reversal->unrestored))->toBe(['7: It no longer exists.']);
});

it('reports a write whose outcome nobody knows', function (): void {
    $this->site->wrote('post', '7', ['title' => 'Old'], ['title' => 'New'], ChangeStatus::Applying);
    $this->site->wrote('post', null, null, ['title' => 'Made'], ChangeStatus::Failed);
    ($this->end)(RunStatus::Failed);

    expect(($this->whys)(($this->undo)()->unrestored))->toBe(['7: Nobody knows what it did.'])
        ->and($this->site->restores)->toBe([]);
});

it('leaves an object a restore failed on, restores the others, and tries it again', function (): void {
    $older = $this->site->wrote('post', '7', ['title' => 'Old'], ['title' => 'New']);
    $newer = $this->site->wrote('post', '7', ['title' => 'New'], ['title' => 'Newer']);
    $other = $this->site->wrote('post', '8', ['title' => 'Old'], ['title' => 'New']);
    $refused = $this->site->wrote('term', '3', null, ['name' => 'Made']);
    $this->site->failing = static fn ($change): ?string => in_array($change->change->objectId, ['7', '3'], true) ? 'Refused.' : null;
    ($this->end)();

    $first = ($this->undo)();

    expect($first->restored)->toBe(1)
        ->and(($this->whys)($first->unrestored))->toBe(['3: Refused.', '7: Refused.', '7: A later change of it could not be undone.'])
        ->and($this->site->status($refused))->toBe(ChangeStatus::Undoing)
        ->and($this->site->status($newer))->toBe(ChangeStatus::Undoing)
        ->and($this->site->status($older))->toBe(ChangeStatus::Applied)
        ->and($this->site->status($other))->toBe(ChangeStatus::Undone);

    $this->site->failing = null;

    expect(($this->undo)()->complete())->toBeTrue()
        ->and($this->site->objects)->toBe(['post#7' => ['title' => 'Old'], 'post#8' => ['title' => 'Old']]);
});

it('says so when what it wrote does not read as before', function (): void {
    $older = $this->site->wrote('post', '7', ['title' => 'Old'], ['title' => 'New']);
    $newer = $this->site->wrote('post', '7', ['title' => 'New'], ['title' => 'Newer']);
    $this->site->ignores = 'post#7';
    ($this->end)();

    $reversal = ($this->undo)();

    expect($reversal->complete())->toBeFalse()
        ->and(($this->whys)($reversal->unrestored))->toBe(['7: It was written back, and does not read as before.', '7: A later change of it could not be undone.'])
        ->and($this->site->status($newer))->toBe(ChangeStatus::Undone)
        ->and($this->site->status($older))->toBe(ChangeStatus::Applied);
});

it('does not take back twice a change restored before the process died', function (): void {
    $creation = $this->site->wrote('post', '8', null, ['title' => 'Made', 'post_status' => 'draft']);
    $change = $this->site->wrote('post', '7', ['title' => 'Old', 'body' => 'a'], ['title' => 'New', 'body' => 'b']);
    // Both restores were cut short: one done and not recorded, one half done.
    $this->site->objects['post#8']['post_status'] = 'trash';
    $this->site->objects['post#7'] = ['title' => 'Old', 'body' => 'b'];
    $this->site->mark($creation, ChangeStatus::Undoing);
    $this->site->mark($change, ChangeStatus::Undoing);
    ($this->end)();

    expect(($this->undo)()->complete())->toBeTrue()
        ->and($this->site->restores)->toBe(['post#7'])
        ->and($this->site->objects['post#7'])->toBe(['title' => 'Old', 'body' => 'a'])
        ->and($this->site->status($creation))->toBe(ChangeStatus::Undone);
});

it('leaves what someone writes while the newer changes are restored', function (): void {
    $this->site->wrote('post', '7', ['title' => 'Old'], ['title' => 'New']);
    $this->site->wrote('post', '8', ['title' => 'Old'], ['title' => 'New']);
    $this->site->after = function (): void {
        $this->site->objects['post#7']['title'] = 'Edited meanwhile';
    };
    ($this->end)();

    $reversal = ($this->undo)();

    expect($reversal->restored)->toBe(1)
        ->and(($this->whys)($reversal->unrestored))->toBe(['7: It changed while the run was being undone.'])
        ->and($this->site->objects['post#7']['title'])->toBe('Edited meanwhile');
});

it('discards what the run still proposed once it is taken back', function (): void {
    $this->site->wrote('post', '7', ['title' => 'Old'], ['title' => 'New']);
    $proposal = $this->site->wrote('post', '8', ['title' => 'Old'], ['title' => 'New'], ChangeStatus::Pending);
    ($this->end)();
    ($this->undo)();

    expect($this->site->status($proposal))->toBe(ChangeStatus::Discarded);
});

it('has nothing to undo twice', function (): void {
    $this->site->wrote('post', '7', ['title' => 'Old'], ['title' => 'New']);
    ($this->end)();
    ($this->undo)();

    expect(fn () => ($this->undo)())->toThrow(ChangesetException::class, 'nothing left to undo');
});

it('refuses a run that may still write', function (RunStatus $status): void {
    $this->site->wrote('post', '7', ['title' => 'Old'], ['title' => 'New']);
    $running = $this->doubles->update($this->doubles->runs['run-1']->become(RunStatus::Running, new DateTimeImmutable));

    if ($status !== RunStatus::Running) {
        $this->doubles->update($running->become($status, new DateTimeImmutable));
    }

    expect(fn () => ($this->undo)())->toThrow(ChangesetException::class, 'is not over')
        ->and($this->site->restores)->toBe([]);
})->with([RunStatus::Running, RunStatus::AwaitingApproval]);

it('refuses who may not approve', function (Closure $remove, string $exception): void {
    $this->site->wrote('post', '7', ['title' => 'Old'], ['title' => 'New']);
    ($this->end)();
    $remove($this->doubles);

    expect(fn () => ($this->undo)())->toThrow($exception)
        ->and($this->site->restores)->toBe([]);
})->with([
    'an agent' => [fn (RunDoubles $doubles) => $doubles->agentUsers = [9], ApprovalException::class],
    'no right' => [fn (RunDoubles $doubles) => $doubles->withoutRight = [9], ApprovalException::class],
]);
