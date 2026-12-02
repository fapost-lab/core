<?php

declare(strict_types=1);

namespace App\Domains\Conversation\Store\Postgres;

use App\Domains\Conversation\Contracts\ConversationEraserInterface;
use App\Domains\Conversation\DTO\ErasedMessages;
use App\Domains\Conversation\DTO\OrphanThreadPage;
use App\Domains\Conversation\DTO\ThreadMessageCount;
use App\Domains\Media\Support\MediaFileIdScanner;
use Closure;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use InvalidArgumentException;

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
 *
 * The orphan finders only read: they walk the message store one partition at a time through `thread_idx` and name the
 * thread ids that have no row in `conversations`. A partition is never dropped or detached.
 */
final readonly class PostgresConversationEraser implements ConversationEraserInterface
{
    private const string LOCK_TIMEOUT = '5s';

    private const string LOCK_NOT_AVAILABLE = '55P03';

    private const string NIL_UUID = '00000000-0000-0000-0000-000000000000';

    private const string CURSOR_SEPARATOR = '|';

    /** The partition of the single unpartitioned table of the test connection. */
    private const string WHOLE_TABLE = 'conversation_messages';

    public function __construct(
        private ConnectionResolverInterface $database,
        private ConversationPartitionManager $partitions,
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

    public function orphanedThreadIds(string $tenantId, ?string $cursor, int $limit): OrphanThreadPage
    {
        if ($limit < 1) {
            return new OrphanThreadPage([], null);
        }

        $pgsql      = 'pgsql' === $this->connection()->getDriverName();
        $partitions = $pgsql ? $this->partitions->listMonthlyPartitions() : [self::WHOLE_TABLE];

        [$partition, $last] = $this->positionOf($cursor, $partitions);

        if (null === $partition) {
            return new OrphanThreadPage([], null);
        }

        $scanned = $pgsql
            ? $this->skipScanThreads($tenantId, $partition, $last, $limit)
            : $this->distinctThreads($tenantId, $last, $limit);

        $exhausted = count($scanned) < $limit;
        $next      = $exhausted
            ? $this->partitionAfter($partition, $partitions)
            : $partition;

        return new OrphanThreadPage(
            $this->withoutThreadRow($scanned),
            null === $next ? null : $next . self::CURSOR_SEPARATOR . ($exhausted ? '' : (string) end($scanned)),
        );
    }

    public function countThreadMessages(string $tenantId, array $conversationIds): ThreadMessageCount
    {
        if ([] === $conversationIds) {
            return ThreadMessageCount::none();
        }

        $row = $this->messages()
            ->where('tenant_id', $tenantId)
            ->whereIn('conversation_id', array_values($conversationIds))
            ->selectRaw('count(*) as messages, count(media) as with_media')
            ->first();

        return new ThreadMessageCount((int) ($row->messages ?? 0), (int) ($row->with_media ?? 0));
    }

    public function orphanedNotificationThreadIds(int $limit, ?string $after): OrphanThreadPage
    {
        if ($limit < 1) {
            return new OrphanThreadPage([], null);
        }

        $query = $this->connection()->table('notifications')
            ->selectRaw("id, {$this->notificationThreadField()} AS thread_id")
            ->orderBy('id')
            ->limit($limit);

        if (null !== $after && '' !== $after) {
            $query->where('id', '>', $after);
        }

        $rows = $query->get()->all();
        $ids  = [];

        foreach ($rows as $row) {
            if (is_string($row->thread_id) && Str::isUuid($row->thread_id)) {
                $ids[$row->thread_id] = $row->thread_id;
            }
        }

        return new OrphanThreadPage(
            $this->withoutThreadRow(array_values($ids)),
            count($rows) < $limit ? null : (string) end($rows)->id,
        );
    }

    public function countThreadNotifications(array $conversationIds): int
    {
        if ([] === $conversationIds) {
            return 0;
        }

        $placeholders = implode(', ', array_fill(0, count($conversationIds), '?'));

        return $this->connection()->table('notifications')
            ->whereRaw("{$this->notificationThreadField()} IN ({$placeholders})", array_values($conversationIds))
            ->count();
    }

    /**
     * Where an orphan walk is: the partition to read and the last thread id it returned there. A cursor naming a
     * partition that is gone (a prune dropped it) continues in the next one.
     *
     * @param  list<string>  $partitions
     *
     * @return array{0: string|null, 1: string} null partition when the walk is over
     */
    private function positionOf(?string $cursor, array $partitions): array
    {
        if (null === $cursor || '' === $cursor) {
            return [$partitions[0] ?? null, ''];
        }

        [$partition, $last] = array_pad(explode(self::CURSOR_SEPARATOR, $cursor, 2), 2, '');

        if (in_array($partition, $partitions, true)) {
            return [$partition, '' === $last || Str::isUuid($last) ? $last : ''];
        }

        foreach ($partitions as $candidate) {
            if (strcmp($candidate, $partition) > 0) {
                return [$candidate, ''];
            }
        }

        return [null, ''];
    }

    /**
     * @param  list<string>  $partitions  oldest first
     */
    private function partitionAfter(string $partition, array $partitions): ?string
    {
        foreach ($partitions as $candidate) {
            if (strcmp($candidate, $partition) > 0) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * The next distinct thread ids of the tenant in one partition, found one index descent each: `thread_idx` starts with the thread
     * id, so a thread with a million messages costs one probe, not a million index entries. The partition's name comes
     * from the catalog listing and is checked against the partition pattern before it is put into the statement.
     *
     * @return list<string>
     */
    private function skipScanThreads(string $tenantId, string $partition, string $last, int $limit): array
    {
        if (1 !== preg_match('/^conversation_messages_\d{4}_\d{2}$/', $partition)) {
            throw new InvalidArgumentException("Invalid partition name: {$partition}");
        }

        $schema = (string) ($this->connection()->selectOne('SELECT current_schema() AS schema_name')->schema_name ?? '');
        $table  = '"' . str_replace('"', '""', $schema) . "\".\"{$partition}\"";

        $rows = $this->connection()->select(
            "WITH RECURSIVE threads(conversation_id, n) AS (
                (SELECT conversation_id, 1 FROM {$table} WHERE tenant_id = ?::uuid AND conversation_id > ?::uuid ORDER BY conversation_id LIMIT 1)
                UNION ALL
                SELECT (SELECT m.conversation_id FROM {$table} m WHERE m.tenant_id = ?::uuid AND m.conversation_id > t.conversation_id ORDER BY m.conversation_id LIMIT 1), t.n + 1
                FROM threads t WHERE t.n < ? AND t.conversation_id IS NOT NULL
            )
            SELECT conversation_id FROM threads WHERE conversation_id IS NOT NULL",
            [$tenantId, '' === $last ? self::NIL_UUID : $last, $tenantId, $limit],
        );

        return array_values(array_map(static fn (object $row): string => mb_strtolower((string) $row->conversation_id), $rows));
    }

    /**
     * The same walk on the single unpartitioned table of the test connection.
     *
     * @return list<string>
     */
    private function distinctThreads(string $tenantId, string $last, int $limit): array
    {
        $query = $this->messages()->select('conversation_id')->distinct()->where('tenant_id', $tenantId);

        if ('' !== $last) {
            $query->where('conversation_id', '>', $last);
        }

        /** @var list<string> $ids */
        $ids = $query->orderBy('conversation_id')->limit($limit)->pluck('conversation_id')
            ->map(static fn (mixed $id): string => mb_strtolower((string) $id))
            ->all();

        return $ids;
    }

    /**
     * The ids among `$threadIds` that have no row in `conversations` (an anti-join on its primary key), compared in
     * lower case and returned as given, so an exact-text delete on the stored value still matches. The thread's tenant
     * is not asked: a row of another tenant under the same id is a reason to keep, never to erase.
     *
     * @param  list<string>  $threadIds
     *
     * @return list<string>
     */
    private function withoutThreadRow(array $threadIds): array
    {
        if ([] === $threadIds) {
            return [];
        }

        $existing = $this->connection()->table('conversations')
            ->whereIn('id', array_values(array_unique(array_map(mb_strtolower(...), $threadIds))))
            ->pluck('id')
            ->map(static fn (mixed $id): string => mb_strtolower((string) $id))
            ->flip()
            ->all();

        return array_values(array_filter($threadIds, static fn (string $id): bool => ! isset($existing[mb_strtolower($id)])));
    }

    private function notificationThreadField(): string
    {
        return 'pgsql' === $this->connection()->getDriverName()
            ? "(data::jsonb ->> 'conversation_id')"
            : "json_extract(data, '\$.conversation_id')";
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
