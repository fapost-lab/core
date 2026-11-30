<?php

declare(strict_types=1);

namespace App\Domains\Conversation\Store\Postgres;

use App\Domains\Conversation\Contracts\ConversationEraserInterface;
use App\Domains\Conversation\DTO\ErasedMessages;
use App\Domains\Media\Support\MediaFileIdScanner;
use Closure;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;

/**
 * Row deletes of an erased owner's transcript over the Postgres driver. A batch picks the next rows of the owner
 * through the thread or contact index, in no order, and deletes exactly those rows by their primary key
 * `(id, created_at)` — every partition is searched, none is dropped or detached — in one transaction with whatever the
 * caller records through `$withinTransaction`.
 *
 * Every delete repeats the tenant and the owner's own predicate beside the keys, and an empty id list returns before
 * any query. On PostgreSQL a batch waits at most {@see self::LOCK_TIMEOUT} for a row lock (a prune may hold a
 * partition) and then gives the segment up; the keys are row-value pairs there, so each partition is reached by its
 * primary key.
 */
final readonly class PostgresConversationEraser implements ConversationEraserInterface
{
    private const string LOCK_TIMEOUT = '5s';

    private const string LOCK_NOT_AVAILABLE = '55P03';

    public function __construct(
        private ConnectionResolverInterface $database,
    ) {
    }

    public function deleteContactMessages(string $tenantId, string $contactId, int $limit, ?Closure $withinTransaction = null): ErasedMessages
    {
        return $this->deleteBatch(
            $limit,
            $withinTransaction,
            fn (): Builder => $this->messages()->where('tenant_id', $tenantId)->where('contact_id', $contactId),
        );
    }

    public function deleteThreadMessages(string $tenantId, array $conversationIds, int $limit, ?Closure $withinTransaction = null): ErasedMessages
    {
        if ([] === $conversationIds) {
            return new ErasedMessages(0, []);
        }

        return $this->deleteBatch(
            $limit,
            $withinTransaction,
            fn (): Builder => $this->messages()->where('tenant_id', $tenantId)->whereIn('conversation_id', $conversationIds),
        );
    }

    public function deleteThreadNotifications(array $conversationIds): int
    {
        if ([] === $conversationIds) {
            return 0;
        }

        $placeholders = implode(', ', array_fill(0, count($conversationIds), '?'));
        $field        = 'pgsql' === $this->connection()->getDriverName()
            ? "(data::jsonb ->> 'conversation_id')"
            : "json_extract(data, '\$.conversation_id')";

        return $this->connection()->table('notifications')
            ->whereRaw("{$field} IN ({$placeholders})", array_values($conversationIds))
            ->delete();
    }

    /**
     * @param  Closure(): Builder  $scope  a fresh query limited to the tenant and the owner
     * @param  (Closure(ErasedMessages): void)|null  $withinTransaction
     */
    private function deleteBatch(int $limit, ?Closure $withinTransaction, Closure $scope): ErasedMessages
    {
        if ($limit < 1) {
            return new ErasedMessages(0, []);
        }

        $connection = $this->connection();

        try {
            return $connection->transaction(function () use ($connection, $limit, $withinTransaction, $scope): ErasedMessages {
                $pgsql = 'pgsql' === $connection->getDriverName();

                if ($pgsql) {
                    $connection->statement('SET LOCAL lock_timeout = \'' . self::LOCK_TIMEOUT . '\'');
                }

                // Locked: a late media update of a picked row waits for this commit, so it finds the row gone instead of
                // naming a file after the batch read the row's media.
                $rows = $scope()->limit($limit)->lockForUpdate()->get(['id', 'created_at', 'media'])->all();

                if ([] === $rows) {
                    return new ErasedMessages(0, []);
                }

                $mediaFileIds = [];

                foreach ($rows as $row) {
                    foreach (MediaFileIdScanner::fromJson($row->media) as $id) {
                        $mediaFileIds[$id] = true;
                    }
                }

                $query = $scope();

                if ($pgsql) {
                    $pairs = implode(', ', array_fill(0, count($rows), '(?, ?::timestamptz)'));
                    $query->whereRaw("(id, created_at) IN ({$pairs})", array_merge(
                        ...array_map(static fn (object $row): array => [$row->id, $row->created_at], $rows),
                    ));
                } else {
                    $query->whereIn('id', array_map(static fn (object $row): string => (string) $row->id, $rows));
                }

                $result = new ErasedMessages($query->delete(), array_keys($mediaFileIds));

                if (null !== $withinTransaction) {
                    $withinTransaction($result);
                }

                return $result;
            });
        } catch (QueryException $exception) {
            if (self::LOCK_NOT_AVAILABLE === $exception->getCode()) {
                return ErasedMessages::lockTimedOut();
            }

            throw $exception;
        }
    }

    private function messages(): Builder
    {
        return $this->connection()->table('conversation_messages');
    }

    private function connection(): ConnectionInterface
    {
        // Resolved on every call: the default connection follows the tenant switch of the running job.
        return $this->database->connection();
    }
}
