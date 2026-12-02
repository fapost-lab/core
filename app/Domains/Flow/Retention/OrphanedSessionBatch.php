<?php

declare(strict_types=1);

namespace App\Domains\Flow\Retention;

/**
 * One step of a walk over the orphaned root sessions of a rule: the sessions to erase (the roots found, each with
 * every session below it) and where the walk goes on. A root that is still running stays and is only counted.
 */
final readonly class OrphanedSessionBatch
{
    /**
     * @param  list<string>  $ids  the roots and their descendants
     * @param  list<string>  $rootIds  the roots among them
     * @param  string|null  $cursor  the last root scanned; null when the walk is over
     */
    public function __construct(
        public array $ids,
        public array $rootIds,
        public int $notFinished,
        public ?string $cursor,
    ) {
    }

    public function descendants(): int
    {
        return count($this->ids) - count($this->rootIds);
    }
}
