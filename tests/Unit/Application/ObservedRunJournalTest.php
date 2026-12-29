<?php

declare(strict_types=1);

use Pollora\Adi\Application\ObservedRunJournal;
use Pollora\Adi\Domain\Port\Observer;
use Pollora\Adi\Domain\Run\RunEvent;
use Pollora\Adi\Domain\Run\RunEventType;
use Pollora\Adi\Testing\InMemoryRunJournal;

it('stores a fact before telling every observer, and reads from the journal it wraps', function (): void {
    $stored = new InMemoryRunJournal;
    $observer = new class($stored) implements Observer
    {
        /** @var list<int> */
        public array $storedWhenTold = [];

        public function __construct(private readonly InMemoryRunJournal $stored) {}

        public function notify(RunEvent $event): void
        {
            $this->storedWhenTold[] = count($this->stored->of($event->runId));
        }
    };
    $journal = new ObservedRunJournal($stored, $observer, $observer);
    $event = new RunEvent('run-1', RunEventType::ToolCalled, new DateTimeImmutable);

    $journal->record($event);

    expect($observer->storedWhenTold)->toBe([1, 1])->and($journal->of('run-1'))->toBe([$event]);
});

it('keeps the error of an observer out of the run, and its message out of the log', function (): void {
    $broken = new class implements Observer
    {
        public function notify(RunEvent $event): void
        {
            throw new RuntimeException('secret of the run');
        }
    };
    $other = new class implements Observer
    {
        public int $told = 0;

        public function notify(RunEvent $event): void
        {
            $this->told++;
        }
    };
    $log = tempnam(sys_get_temp_dir(), 'adi');
    $previous = ini_set('error_log', $log);

    (new ObservedRunJournal(new InMemoryRunJournal, $broken, $other))->record(new RunEvent('run-1', RunEventType::ModelCalled, new DateTimeImmutable));
    ini_set('error_log', (string) $previous);

    expect($other->told)->toBe(1)
        ->and(file_get_contents($log))->toContain('RuntimeException')->not->toContain('secret of the run');

    unlink($log);
});
