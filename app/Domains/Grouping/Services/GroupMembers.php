<?php

declare(strict_types=1);

namespace App\Domains\Grouping\Services;

use App\Domains\Grouping\Contracts\GroupMembersInterface;
use App\Domains\Grouping\DTOs\GroupMemberCounts;
use LogicException;

/**
 * The registry of group members: asks every registered {@see GroupMembersInterface} once for a page of groups and
 * folds the answers into one {@see GroupMemberCounts} per group.
 *
 * A member kind belongs to exactly one source: two sources claiming the same kind, or a source answering for a kind it
 * did not declare, would add unrelated counts up silently, so both stop the question with a {@see LogicException}.
 *
 * It holds the sources' instances for the length of one scope, never a count: every question goes to the database.
 */
final readonly class GroupMembers
{
    /**
     * @param  iterable<GroupMembersInterface>  $sources
     */
    public function __construct(
        private iterable $sources,
    ) {
    }

    /**
     * @param  list<string>  $groupIds
     *
     * @return array<string, GroupMemberCounts> one entry per listed group, empty when it holds nothing
     *
     * @throws LogicException when two sources claim one kind, or a source counts a kind it did not declare
     */
    public function countFor(string $tenantId, array $groupIds): array
    {
        $sources = [];

        foreach ($this->sources as $source) {
            $sources[] = $source;
        }

        $owners   = $this->kindOwners($sources);
        $groupIds = array_values(array_unique($groupIds));
        $byGroup  = array_fill_keys($groupIds, []);

        if ([] === $groupIds) {
            return [];
        }

        foreach ($sources as $source) {
            foreach ($source->countByGroup($tenantId, $groupIds) as $groupId => $kinds) {
                if (! array_key_exists($groupId, $byGroup)) {
                    continue;
                }

                foreach ($kinds as $kind => $count) {
                    if (($owners[$kind] ?? null) !== $source) {
                        throw new LogicException(sprintf(
                            "Group member source %s counted kind '%s', which it does not declare in kinds().",
                            $source::class,
                            $kind,
                        ));
                    }

                    if ($count > 0) {
                        $byGroup[$groupId][$kind] = ($byGroup[$groupId][$kind] ?? 0) + $count;
                    }
                }
            }
        }

        return array_map(static fn (array $kinds): GroupMemberCounts => new GroupMemberCounts($kinds), $byGroup);
    }

    /**
     * @param  list<GroupMembersInterface>  $sources  taken once per question: the tagged set builds new instances on
     *                                               every pass, so ownership is checked against this one list
     *
     * @return array<string, GroupMembersInterface> kind => the one source that declares it
     *
     * @throws LogicException when two sources declare the same kind
     */
    private function kindOwners(array $sources): array
    {
        $owners = [];

        foreach ($sources as $source) {
            foreach ($source->kinds() as $kind) {
                if (isset($owners[$kind]) && $owners[$kind] !== $source) {
                    throw new LogicException(sprintf(
                        "Group member kind '%s' is claimed by both %s and %s; a kind belongs to one source.",
                        $kind,
                        $owners[$kind]::class,
                        $source::class,
                    ));
                }

                $owners[$kind] = $source;
            }
        }

        return $owners;
    }
}
