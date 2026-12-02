<?php

declare(strict_types=1);

namespace App\Domains\Flow\Retention;

/**
 * What a sweep would erase among the sessions, counted without writing anything.
 */
final readonly class OrphanedSessionCounts
{
    public function __construct(
        public int $withContact,
        public int $ofDeletedFlows,
        public int $ofDeletedContacts,
        public int $descendants,
        public int $history,
        public int $logs,
        public int $ambiguousKept,
        public int $notFinishedSkipped,
    ) {
    }
}
