<?php

declare(strict_types=1);

namespace App\Domains\Conversation\Store\Postgres;

use App\Domains\Conversation\Contracts\ConversationExportReaderInterface;
use Illuminate\Database\ConnectionResolverInterface;
use InvalidArgumentException;

/**
 * Reads the transcript for the workspace export over the Postgres driver: one query over the partitioned root by the
 * message id (the planner merges the partitions' primary-key indexes, so each page touches only the rows it returns).
 * Works on the single unpartitioned table of the test connection alike.
 */
final readonly class PostgresConversationExportReader implements ConversationExportReaderInterface
{
    /** @var list<string> */
    private const array COLUMNS = [
        'id', 'tenant_id', 'conversation_id', 'contact_id', 'assistant_id', 'channel_id', 'direction', 'sender_type',
        'sender_staff_user_id', 'content_type', 'text', 'payload', 'media', 'provider_message_id',
        'reply_to_provider_message_id', 'status', 'error', 'origin', 'origin_ref', 'idempotency_key', 'created_at',
    ];

    public function __construct(private ConnectionResolverInterface $database)
    {
    }

    public function messagesAfter(array $columns, ?string $afterId, int $limit): array
    {
        $unknown = array_diff($columns, self::COLUMNS);

        if ([] !== $unknown) {
            throw new InvalidArgumentException('Unknown message column: ' . implode(', ', $unknown));
        }

        // Resolved on every call: the default connection follows the tenant switch of the running job.
        $query = $this->database->connection()->table('conversation_messages')->select($columns)->orderBy('id')->limit($limit);

        if (null !== $afterId) {
            $query->where('id', '>', $afterId);
        }

        return $query->get()->map(static fn (object $row): array => (array) $row)->all();
    }
}
