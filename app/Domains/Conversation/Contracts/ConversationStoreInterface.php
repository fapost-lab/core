<?php

declare(strict_types=1);

namespace App\Domains\Conversation\Contracts;

use App\Domains\Conversation\DTO\ConversationRef;
use App\Domains\Conversation\DTO\MessageLogEntry;
use App\Domains\Conversation\Enums\DeliveryStatus;

/**
 * Low-level storage backend port. Each driver (Postgres today, ClickHouse later)
 * implements this; nothing outside a driver knows where messages physically live
 * (spec §2 — the main architectural invariant).
 */
interface ConversationStoreInterface
{
    /**
     * Guarantee the thread exists and return its id. Idempotent by {@see ConversationRef}.
     */
    public function ensureConversation(ConversationRef $ref): string;

    /**
     * Append a message. Idempotent by (conversation_id, direction, idempotency_key).
     *
     * The message and the thread's aggregates are written together. A thread that no longer exists (its owner was
     * deleted and erased) stores nothing.
     *
     * @return string|null  The stored message id, or null when nothing was stored: the message already existed
     *                      (duplicate) or the thread is gone.
     */
    public function appendMessage(string $conversationId, MessageLogEntry $entry): ?string;

    /**
     * Replace the media descriptors of a stored message (async media fetch, §6.1).
     *
     * @param  list<array<string, mixed>>  $media
     *
     * @return bool false when the message no longer exists (nothing was updated)
     */
    public function updateMessageMedia(string $messageId, array $media): bool;

    /**
     * Whether the message is still stored.
     */
    public function messageExists(string $messageId): bool;

    /**
     * Move an outbound message of the channel, found by provider message id, forward
     * to the given delivery status. Never moves a status backwards; an unknown id is
     * a no-op.
     *
     * @return string|null the assistant id of the message whose status moved; null when nothing moved
     *                     (unknown id, an early or backward receipt, an inbound row)
     */
    public function updateStatus(string $channelId, string $providerMessageId, DeliveryStatus $status): ?string;
}
