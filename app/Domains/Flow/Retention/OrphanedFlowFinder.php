<?php

declare(strict_types=1);

namespace App\Domains\Flow\Retention;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Finds what an assistant's deletion left behind before deleting an assistant took its flows with it: drafts and
 * flow groups whose `assistant_id` points at an assistant that no longer exists, and the triggers of those flows.
 *
 * Every selection is an anti-join on the assistants' primary key (`NOT EXISTS`), in the tenant, and nothing here
 * writes. A trigger left with no assistant whose flow has no draft at all is not provably a deleted assistant's: it is
 * only counted ({@see self::countAmbiguousTriggers()}), never named for erasure.
 */
final readonly class OrphanedFlowFinder
{
    public function __construct(
        private ConnectionResolverInterface $database,
    ) {
    }

    /**
     * The next flow ids of deleted assistants after `$after`, in the order of the ids; fewer than `$limit` means the
     * walk is over.
     *
     * @return list<string>
     */
    public function nextFlowIds(string $tenantId, ?string $after, int $limit): array
    {
        if ($limit < 1) {
            return [];
        }

        $query = $this->ofDeletedAssistants($tenantId, 'flow_drafts', $this->connection()->table('flow_drafts'));

        if (null !== $after && '' !== $after) {
            $query->where('flow_drafts.flow_id', '>', $after);
        }

        /** @var list<string> $ids */
        $ids = $query->orderBy('flow_drafts.flow_id')->limit($limit)->pluck('flow_drafts.flow_id')
            ->map(static fn (mixed $id): string => mb_strtolower((string) $id))
            ->all();

        return $ids;
    }

    public function countFlows(string $tenantId): int
    {
        return $this->ofDeletedAssistants($tenantId, 'flow_drafts', $this->connection()->table('flow_drafts'))->count();
    }

    /**
     * The triggers still switched on of flows whose assistant is gone: they keep firing until the sweep stops them.
     */
    public function countActiveTriggers(string $tenantId): int
    {
        return $this->connection()->table('flow_triggers')
            ->where('flow_triggers.tenant_id', $tenantId)
            ->where('flow_triggers.is_active', true)
            ->whereExists(fn (QueryBuilder $drafts): QueryBuilder => $this->ofDeletedAssistants($tenantId, 'drafts', $drafts->selectRaw('1')->from('flow_drafts as drafts'))
                ->whereColumn('drafts.flow_id', 'flow_triggers.flow_id'))
            ->count();
    }

    public function countGroups(string $tenantId): int
    {
        return $this->connection()->table('flow_groups')
            ->where('tenant_id', $tenantId)
            ->whereNotExists(static fn (QueryBuilder $assistants): QueryBuilder => $assistants
                ->selectRaw('1')
                ->from('assistants')
                ->whereColumn('assistants.id', 'flow_groups.assistant_id'))
            ->count();
    }

    /**
     * Triggers with no assistant and no draft of their flow: nothing says whose they were.
     */
    public function countAmbiguousTriggers(string $tenantId): int
    {
        return $this->connection()->table('flow_triggers')
            ->where('flow_triggers.tenant_id', $tenantId)
            ->whereNull('flow_triggers.assistant_id')
            ->whereNotExists(static fn (QueryBuilder $drafts): QueryBuilder => $drafts
                ->selectRaw('1')
                ->from('flow_drafts as drafts')
                ->where('drafts.tenant_id', $tenantId)
                ->whereColumn('drafts.flow_id', 'flow_triggers.flow_id'))
            ->count();
    }

    /**
     * Narrows a drafts query (the table or its alias is `$alias`) to the tenant's drafts whose assistant has no row.
     */
    private function ofDeletedAssistants(string $tenantId, string $alias, QueryBuilder $drafts): QueryBuilder
    {
        return $drafts
            ->where($alias . '.tenant_id', $tenantId)
            ->whereNotExists(static fn (QueryBuilder $assistants): QueryBuilder => $assistants
                ->selectRaw('1')
                ->from('assistants')
                ->whereColumn('assistants.id', $alias . '.assistant_id'));
    }

    private function connection(): ConnectionInterface
    {
        // Resolved on every call: the default connection follows the tenant switch of the running job.
        return $this->database->connection();
    }
}
