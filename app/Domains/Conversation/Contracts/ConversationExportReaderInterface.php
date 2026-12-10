<?php

declare(strict_types=1);

namespace App\Domains\Conversation\Contracts;

/**
 * Reads a tenant's message transcript for the workspace data export, a keyset page at a time.
 *
 * MAY:      be called inside the tenant's switch, by the export job.
 * MUST:     read by the message id as a keyset (no offset, no long transaction) and answer only columns the driver's
 *           own list names; leave the partition layout to the driver.
 * MUST NOT: write, lock a partition for longer than one page, or return a column that is not asked for.
 * Why:      the transcript's store is swappable; whoever exports it must not know which table or partition holds it.
 */
interface ConversationExportReaderInterface
{
    /**
     * The next messages after `$afterId` (`null` at the start), ordered by id, at most `$limit` of them.
     *
     * @param  list<string>  $columns  columns of a message; an unknown one is refused with InvalidArgumentException
     *
     * @return list<array<string, mixed>>
     */
    public function messagesAfter(array $columns, ?string $afterId, int $limit): array;
}
