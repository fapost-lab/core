<?php

declare(strict_types=1);

namespace App\Domains\Conversation\Store\Postgres;

use App\Domains\Conversation\Contracts\ConversationStoreInterface;
use App\Domains\Conversation\DTO\ConversationRef;
use App\Domains\Conversation\DTO\MessageLogEntry;
use App\Domains\Conversation\Enums\ConversationStatus;
use App\Domains\Conversation\Enums\DeliveryStatus;
use App\Domains\Conversation\Enums\MessageContentType;
use App\Domains\Conversation\Enums\MessageDirection;
use App\Domains\Conversation\Models\Conversation;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Default (Postgres) driver for the conversation transcript. Threads live in the
 * `conversations` aggregate; messages in the monthly-partitioned
 * `conversation_messages`. Writes are idempotent so retried jobs and duplicate
 * deliveries collapse (spec §5, §8).
 */
final readonly class PostgresConversationStore implements ConversationStoreInterface
{
    private const int PREVIEW_LENGTH = 160;

    public function __construct(
        private ConversationPartitionManager $partitions,
    ) {
    }

    public function ensureConversation(ConversationRef $ref): string
    {
        // createOrFirst (insert-first, catch unique violation) is race-safe against
        // conversations_thread_unique under concurrent first messages for the same
        // thread — firstOrCreate would let both workers miss and one throw.
        $conversation = Conversation::query()->createOrFirst(
            [
                'tenant_id'    => $ref->tenantId,
                'assistant_id' => $ref->assistantId,
                'contact_id'   => $ref->contactId,
                'channel_id'   => $ref->channelId,
            ],
            [
                'platform' => $ref->platform,
                'status'   => ConversationStatus::Open->value,
                'meta'     => [],
            ],
        );

        return (string) $conversation->getKey();
    }

    public function appendMessage(string $conversationId, MessageLogEntry $entry): ?string
    {
        // Retry-safe dedup independent of timestamp drift: the unique index also
        // carries created_at (partition-key requirement), so a retry that rebuilds
        // the entry with a fresh occurredAt would slip past it. An explicit check
        // on the stable (conversation_id, direction, idempotency_key) triple closes
        // that gap for every capture path, not just those with a stable timestamp.
        if (null !== $entry->idempotencyKey && $this->alreadyRecorded($conversationId, $entry)) {
            return null;
        }

        $occurredAt = CarbonImmutable::instance(Carbon::instance($entry->occurredAt))->utc();
        $this->partitions->ensureMonthlyPartition($occurredAt);

        $messageId = (string) Str::ulid()->toRfc4122();

        // The message and the thread's aggregates move together: a thread that is gone (its owner was deleted and the
        // erasure took it) updates no row, and then nothing of the message may stay behind.
        try {
            return DB::transaction(function () use ($messageId, $conversationId, $entry, $occurredAt): ?string {
                $inserted = DB::table('conversation_messages')->insertOrIgnore($this->row($messageId, $conversationId, $entry, $occurredAt));

                // A duplicate (unique idempotency collision) inserts 0 rows — do not
                // double-count the aggregate for a message we already recorded.
                if ($inserted < 1) {
                    return null;
                }

                if (0 === $this->bumpAggregate($conversationId, $entry, $occurredAt)) {
                    throw new ThreadGoneException();
                }

                return $messageId;
            });
        } catch (ThreadGoneException) {
            return null;
        }
    }

    public function updateMessageMedia(string $messageId, array $media): bool
    {
        return DB::table('conversation_messages')
            ->where('id', $messageId)
            ->update(['media' => $this->encode($media)]) > 0;
    }

    public function messageExists(string $messageId): bool
    {
        return DB::table('conversation_messages')->where('id', $messageId)->exists();
    }

    public function updateStatus(string $channelId, string $providerMessageId, DeliveryStatus $status): ?string
    {
        $allowedFrom = array_map(static fn (DeliveryStatus $from): string => $from->value, $status->precededBy());

        if ([] === $allowedFrom) {
            return null;
        }

        // One statement: the guarded update and the owner of the row it moved, with no second read to race.
        $placeholders = implode(', ', array_fill(0, count($allowedFrom), '?'));

        // A write that returns rows: it has to reach the write connection, which `select()` would not with a read replica.
        $rows = DB::selectFromWriteConnection(
            'UPDATE conversation_messages SET status = ? WHERE channel_id = ? AND provider_message_id = ? AND direction = ? AND status IN (' . $placeholders . ') RETURNING assistant_id',
            [$status->value, $channelId, $providerMessageId, MessageDirection::Outbound->value, ...$allowedFrom],
        );

        return [] === $rows ? null : (string) $rows[0]->assistant_id;
    }

    /**
     * @return array<string, mixed>
     */
    private function row(string $messageId, string $conversationId, MessageLogEntry $entry, CarbonImmutable $occurredAt): array
    {
        return [
            'id'                           => $messageId,
            'tenant_id'                    => $entry->tenantId,
            'conversation_id'              => $conversationId,
            'contact_id'                   => $entry->contactId,
            'assistant_id'                 => $entry->assistantId,
            'channel_id'                   => $entry->channelId,
            'direction'                    => $entry->direction->value,
            'sender_type'                  => $entry->senderType->value,
            'sender_staff_user_id'         => $entry->senderStaffUserId,
            'content_type'                 => $entry->contentType->value,
            'text'                         => $entry->text,
            'payload'                      => $this->encode($entry->payload),
            'media'                        => $this->encode($entry->media),
            'provider_message_id'          => $entry->providerMessageId,
            'reply_to_provider_message_id' => $entry->replyToProviderMessageId,
            'status'                       => $entry->status->value,
            'error'                        => null,
            'origin'                       => $entry->origin->value,
            'origin_ref'                   => $this->encode($entry->originRef),
            'idempotency_key'              => $entry->idempotencyKey,
            'created_at'                   => $occurredAt->format('Y-m-d H:i:sP'),
        ];
    }

    private function alreadyRecorded(string $conversationId, MessageLogEntry $entry): bool
    {
        return DB::table('conversation_messages')
            ->where('conversation_id', $conversationId)
            ->where('direction', $entry->direction->value)
            ->where('idempotency_key', $entry->idempotencyKey)
            ->exists();
    }

    private function bumpAggregate(string $conversationId, MessageLogEntry $entry, CarbonImmutable $occurredAt): int
    {
        $timestamp = $occurredAt->format('Y-m-d H:i:sP');

        $values = [
            'last_message_at'      => $timestamp,
            'last_message_preview' => $this->preview($entry),
            'message_count'        => DB::raw('message_count + 1'),
            'updated_at'           => Carbon::now(),
        ];

        if (MessageDirection::Inbound === $entry->direction) {
            $values['last_inbound_at'] = $timestamp;
            $values['unread_count']    = DB::raw('unread_count + 1');
        } else {
            $values['last_outbound_at'] = $timestamp;
        }

        return DB::table('conversations')->where('id', $conversationId)->update($values);
    }

    private function preview(MessageLogEntry $entry): string
    {
        if (MessageContentType::Form === $entry->contentType) {
            return Str::limit($this->formPreview($entry->text), self::PREVIEW_LENGTH, '');
        }

        $text = $entry->text ?? match ($entry->contentType) {
            MessageContentType::Callback => trans('conversation.content_types.callback'),
            default                      => "[{$entry->contentType->value}]",
        };

        return Str::limit($text, self::PREVIEW_LENGTH, '');
    }

    /**
     * The list line of a form entry: the label of the kind, then the form's name when the entry carries one.
     */
    private function formPreview(?string $formName): string
    {
        $label = trans('conversation.content_types.form');

        return null === $formName || '' === mb_trim($formName) ? $label : $label . ': ' . $formName;
    }

    /**
     * @param  array<int|string, mixed>  $value
     */
    private function encode(array $value): ?string
    {
        return [] === $value ? null : json_encode($value, JSON_UNESCAPED_UNICODE);
    }
}
