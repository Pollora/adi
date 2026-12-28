<?php

declare(strict_types=1);

namespace Pollora\Adi\Infrastructure\WordPress;

use DateTimeImmutable;
use DateTimeZone;
use Pollora\Adi\Domain\Exception\RunStoreException;
use Pollora\Adi\Domain\Port\RunJournal;
use Pollora\Adi\Domain\Run\RunEvent;
use Pollora\Adi\Domain\Run\RunEventType;
use wpdb;

/**
 * The journal of the runs in the database of the site.
 */
final class WpdbRunJournal implements RunJournal
{
    private readonly RunSchema $schema;

    /**
     * @param  wpdb  $database  The database of the site.
     */
    public function __construct(private readonly wpdb $database)
    {
        $this->schema = new RunSchema($database);
    }

    /**
     * {@inheritDoc}
     *
     * @throws RunStoreException
     */
    public function record(RunEvent $event): void
    {
        $inserted = $this->database->insert($this->schema->events(), [
            'run_id' => $event->runId,
            'type' => $event->type->value,
            'happened_at' => $event->at->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
            'details' => Json::encode($event->details),
        ]);

        if ($inserted === false) {
            throw RunStoreException::writeFailed($this->database->last_error);
        }
    }

    /**
     * {@inheritDoc}
     *
     * @throws RunStoreException
     */
    public function of(string $runId): array
    {
        $rows = $this->database->get_results($this->database->prepare('SELECT * FROM %i WHERE run_id = %s ORDER BY id', $this->schema->events(), $runId), ARRAY_A);

        if ($this->database->last_error !== '') {
            throw RunStoreException::readFailed($this->database->last_error);
        }

        $utc = new DateTimeZone('UTC');

        return array_values(array_map(static function (array $row) use ($utc): RunEvent {
            /** @var array<string, mixed> $details */
            $details = Json::decode((string) $row['details']);

            return new RunEvent(
                (string) $row['run_id'],
                RunEventType::from((string) $row['type']),
                new DateTimeImmutable((string) $row['happened_at'], $utc),
                $details,
            );
        }, (array) $rows));
    }
}
