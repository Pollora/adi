<?php

declare(strict_types=1);

namespace Pollora\Adi\Domain\Port;

use Pollora\Adi\Domain\Model\Message;

/**
 * Keeps what was said during a run, so that another process can carry it on.
 */
interface ConversationStore
{
    /**
     * Keep a message at its place. A place is written once: a second process
     * carrying on the same run gets an error instead of mixing its answers in.
     *
     * @param  int  $position  Zero for the first message of the run.
     */
    public function append(string $runId, int $position, Message $message): void;

    /**
     * The messages of a run, first to last.
     *
     * @return list<Message>
     */
    public function of(string $runId): array;
}
