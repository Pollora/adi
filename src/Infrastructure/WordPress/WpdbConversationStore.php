<?php

declare(strict_types=1);

namespace Pollora\Adi\Infrastructure\WordPress;

use Pollora\Adi\Domain\Exception\RunStoreException;
use Pollora\Adi\Domain\Model\Message;
use Pollora\Adi\Domain\Port\ConversationStore;
use wpdb;

/**
 * The conversations of the runs in the database of the site.
 */
final class WpdbConversationStore implements ConversationStore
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
    public function append(string $runId, int $position, Message $message): void
    {
        $inserted = $this->database->insert($this->schema->messages(), [
            'run_id' => $runId,
            'seq' => $position,
            'message' => Json::encode(MessageCodec::toArray($message)),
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
        $rows = $this->database->get_col($this->database->prepare('SELECT message FROM %i WHERE run_id = %s ORDER BY seq', $this->schema->messages(), $runId));

        if ($this->database->last_error !== '') {
            throw RunStoreException::readFailed($this->database->last_error);
        }

        return array_values(array_map(
            static fn (mixed $json): Message => MessageCodec::fromArray(Json::decode((string) $json)),
            $rows,
        ));
    }
}
