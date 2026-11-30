<?php

declare(strict_types=1);

namespace App\Domains\Conversation\Jobs;

use App\Domains\Conversation\Contracts\ConversationStoreInterface;
use App\Domains\Conversation\DTO\MessageLogEntry;
use App\Domains\Conversation\Enums\MessageDirection;
use App\Domains\Conversation\Live\ConversationActivityNotifier;
use App\Domains\Conversation\Notifications\ConversationOperatorNotifier;
use App\Domains\Conversation\Services\MessageRedaction;
use App\Domains\Conversation\Settings\ConversationSettings;
use App\Domains\Tenancy\Contracts\TenantRepositoryInterface;
use App\Domains\Tenancy\Services\TenantSwitcher;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * Persists one transcript message into the configured store driver. Runs on the
 * low-priority `messaging.logging` queue so log volume (broadcast especially)
 * never competes with transactional traffic. Idempotent by design — the store
 * collapses duplicates, so retries are safe.
 */
final class PersistConversationMessageJob implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly MessageLogEntry $entry,
    ) {
        $this->onQueue('messaging.logging');
    }

    public function handle(
        ConversationStoreInterface $store,
        TenantRepositoryInterface $tenants,
        TenantSwitcher $switcher,
        ConversationActivityNotifier $activity,
        ConversationOperatorNotifier $operators,
        MessageRedaction $redaction,
    ): void {
        $tenant = $tenants->getById($this->entry->tenantId);

        $switcher->runForTenant($tenant, function () use ($store, $activity, $operators, $redaction): void {
            // Resolved inside the switch, in the entry's own tenant: a tenant that has turned its log off after the
            // entry was queued writes nothing. The memo is per tenant id, so a scoped instance is safe either way.
            $settings = app(ConversationSettings::class);

            if (! $settings->loggingEnabled()) {
                return;
            }

            // Redacted inside the tenant switch, and only here: a redactor that throws fails the job, so nothing is ever
            // stored raw. What was sent to the channel is untouched, and media is not redacted.
            $entry = $redaction->apply($this->entry);

            try {
                $conversationId = $store->ensureConversation($entry->ref());
            } catch (QueryException $exception) {
                if (! $this->isMissingOwner($exception)) {
                    throw $exception;
                }

                // The assistant, channel or contact was deleted (and is being erased) after the entry was queued.
                // Retrying cannot help, and the entry must not outlive its owner, so it is dropped here: no retry,
                // and neither the text nor the exception (whose message quotes values) is logged or kept in
                // `failed_jobs`.
                Log::info('conversation.persist.owner_gone', [
                    'tenant_id'  => $this->entry->tenantId,
                    'channel_id' => $this->entry->channelId,
                    'contact_id' => $this->entry->contactId,
                ]);

                return;
            }

            $messageId = $store->appendMessage($conversationId, $entry);

            if (null !== $messageId) {
                $this->fetchMediaIfNeeded($messageId, $settings);

                // An open inbox shows the new message (and the unread count) without waiting for its next poll.
                $activity->touched($this->entry->tenantId, $this->entry->assistantId);

                // The operator holding the thread hears of the contact's message in the bell; a retried job recorded
                // nothing new and says nothing.
                if (MessageDirection::Inbound === $this->entry->direction) {
                    $operators->messageReceived($this->entry->tenantId, $conversationId);
                }
            }
        });
    }

    /**
     * Whether the insert of the thread failed because a row it refers to is gone (PostgreSQL 23503, or the SQLite
     * message used by the test database).
     */
    private function isMissingOwner(QueryException $exception): bool
    {
        return '23503' === (string) $exception->getCode()
            || '23503' === ($exception->errorInfo[0] ?? null)
            || str_contains($exception->getMessage(), 'FOREIGN KEY constraint failed');
    }

    /**
     * Kick off async media ingestion for inbound attachments still pending a
     * download (spec §6.1). Only inbound media is fetched — outbound already
     * references a stored media_file.
     */
    private function fetchMediaIfNeeded(string $messageId, ConversationSettings $settings): void
    {
        if (! $settings->mediaFetchEnabled()) {
            return;
        }

        if (MessageDirection::Inbound !== $this->entry->direction) {
            return;
        }

        $pending = array_filter(
            $this->entry->media,
            static fn (array $descriptor): bool => 'pending' === ($descriptor['status'] ?? null),
        );

        if ([] === $pending) {
            return;
        }

        FetchConversationMediaJob::dispatch(
            $this->entry->tenantId,
            $messageId,
            $this->entry->channelId,
            $this->entry->media,
        );
    }
}
