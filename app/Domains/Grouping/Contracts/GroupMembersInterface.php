<?php

declare(strict_types=1);

namespace App\Domains\Grouping\Contracts;

/**
 * Something whose records can be filed in a content group: it answers how many of them each group holds.
 *
 * Grouping asks and never knows who answers: a domain whose records go into groups implements this next to its own
 * model, and `App\Infrastructure\Grouping` registers it. The same answers guard a group's deletion and fill the counters
 * of the groups screen.
 */
interface GroupMembersInterface
{
    /**
     * The stable member kinds this source answers for, e.g. `['flows', 'templates']` or `['forms']`.
     *
     * @return list<string>
     */
    public function kinds(): array;

    /**
     * How many records of each kind every listed group of the tenant holds. A group with none may be missing.
     *
     * @param  list<string>  $groupIds
     *
     * @return array<string, array<string, int>> group id => kind => count
     */
    public function countByGroup(string $tenantId, array $groupIds): array;
}
