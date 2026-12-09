<?php

declare(strict_types=1);

namespace App\Domains\Grouping\Exceptions;

use App\Domains\Grouping\DTOs\GroupMemberCounts;
use DomainException;

/**
 * A content group still holds records, so deleting it would leave them pointing nowhere (the member columns have no
 * foreign key). The message is for logs; the screen words the refusal from its own translations.
 */
final class ContentGroupNotEmptyException extends DomainException
{
    public function __construct(
        string $groupId,
        public readonly GroupMemberCounts $counts = new GroupMemberCounts(),
    ) {
        parent::__construct("Content group '{$groupId}' still holds {$counts->total()} record(s).");
    }
}
