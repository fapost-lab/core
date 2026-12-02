<?php

declare(strict_types=1);

namespace App\Domains\Conversation\DTO;

/**
 * One step of a walk over thread ids that no thread row backs any more: the orphans found in the stretch this step
 * scanned (possibly none) and where to continue. The cursor is opaque to the caller; `null` means the walk is over.
 */
final readonly class OrphanThreadPage
{
    /**
     * @param  list<string>  $ids  lowercased thread ids with no row in `conversations`
     */
    public function __construct(
        public array $ids,
        public ?string $cursor,
    ) {
    }
}
