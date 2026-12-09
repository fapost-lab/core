<?php

declare(strict_types=1);

namespace App\Domains\Grouping\DTOs;

/**
 * What one group holds, by member kind. A kind nobody filed anything under counts zero.
 */
final readonly class GroupMemberCounts
{
    /**
     * @param  array<string, int>  $byKind  kind => count, only positive counts
     */
    public function __construct(
        public array $byKind = [],
    ) {
    }

    public function of(string $kind): int
    {
        return $this->byKind[$kind] ?? 0;
    }

    public function total(): int
    {
        return array_sum($this->byKind);
    }

    public function isEmpty(): bool
    {
        return 0 === $this->total();
    }
}
