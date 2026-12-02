<?php

declare(strict_types=1);

namespace App\Domains\Conversation\Contracts;

use App\Domains\Conversation\DTO\ErasedMessages;
use App\Domains\Conversation\DTO\OrphanThreadPage;
use App\Domains\Conversation\DTO\ThreadMessageCount;
use Closure;

/**
 * Erases a deleted owner's transcript, a batch at a time. The only path of row deletes from the message store; the
 * retention that drops whole partitions is a separate job.
 *
 * Every method deletes strictly by equality with the ids it is given (with the tenant) and deletes nothing for an
 * empty list. A batch selects, deletes and — through `$withinTransaction` — lets the caller record what it found in
 * the same transaction, so a crash leaves either all of it or none.
 */
interface ConversationEraserInterface
{
    /**
     * Deletes up to `$limit` messages of one contact, whatever their thread.
     *
     * @param  (Closure(ErasedMessages): void)|null  $withinTransaction  called inside the batch's transaction after the delete
     */
    public function deleteContactMessages(string $tenantId, string $contactId, int $limit, ?Closure $withinTransaction = null): ErasedMessages;

    /**
     * Deletes up to `$limit` messages of the given threads.
     *
     * @param  list<string>  $conversationIds
     * @param  (Closure(ErasedMessages): void)|null  $withinTransaction  called inside the batch's transaction after the delete
     */
    public function deleteThreadMessages(string $tenantId, array $conversationIds, int $limit, ?Closure $withinTransaction = null): ErasedMessages;

    /**
     * Deletes the operator notifications that point at the given threads.
     *
     * @param  list<string>  $conversationIds
     *
     * @return int how many notifications were deleted
     */
    public function deleteThreadNotifications(array $conversationIds): int;

    /**
     * The next stretch of thread ids that have messages but no thread row: the owner of such a thread (assistant,
     * channel or contact) was deleted before its messages were erased. Walks the tenant's message store from the
     * cursor (`null` at the start) over at most `$limit` distinct thread ids, and names those among them that have no
     * row in `conversations`. Selects by equality and anti-join only and writes nothing.
     */
    public function orphanedThreadIds(string $tenantId, ?string $cursor, int $limit): OrphanThreadPage;

    /**
     * @param  list<string>  $conversationIds
     */
    public function countThreadMessages(string $tenantId, array $conversationIds): ThreadMessageCount;

    /**
     * The next stretch of thread ids named by operator notifications that have no thread row, in the order of the
     * ids; `$after` is the cursor of the previous page (`null` at the start). Writes nothing.
     */
    public function orphanedNotificationThreadIds(int $limit, ?string $after): OrphanThreadPage;

    /**
     * @param  list<string>  $conversationIds
     */
    public function countThreadNotifications(array $conversationIds): int;
}
