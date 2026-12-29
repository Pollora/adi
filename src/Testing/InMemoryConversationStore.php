<?php

declare(strict_types=1);

namespace Pollora\Adi\Testing;

use LogicException;
use Pollora\Adi\Domain\Model\Message;
use Pollora\Adi\Domain\Port\ConversationStore;

/**
 * Conversations kept for the length of a test.
 */
final class InMemoryConversationStore implements ConversationStore
{
    /** @var array<string, list<Message>> */
    private array $conversations = [];

    public function append(string $runId, int $position, Message $message): void
    {
        if ($position !== count($this->of($runId))) {
            throw new LogicException('Place already written.');
        }

        $this->conversations[$runId][] = $message;
    }

    public function of(string $runId): array
    {
        return $this->conversations[$runId] ?? [];
    }
}
