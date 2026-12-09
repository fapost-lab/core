<?php

declare(strict_types=1);

namespace App\Domains\Grouping\Retention;

use App\Domains\Grouping\Services\GroupMembers;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Erases the content groups a deleted assistant left behind.
 *
 * A group's `assistant_id` has no foreign key, so deleting an assistant does not take its groups: the erasure of the
 * assistant's data deletes them once the records filed in them are gone ({@see self::eraseForAssistant()}), and the
 * orphan sweep finds the ones an earlier deletion missed. The only proof that a group is an orphan is an anti-join on
 * the assistants' primary key, in the tenant; a group of a living assistant is never touched.
 */
final readonly class ContentGroupEraser
{
    /** Orphan groups looked at for members in one query. */
    private const int CHUNK = 500;

    public function __construct(
        private ConnectionResolverInterface $database,
        private GroupMembers $members,
    ) {
    }

    /**
     * The assistant's groups, once the records filed in them are gone.
     */
    public function eraseForAssistant(string $tenantId, string $assistantId): int
    {
        return $this->connection()->table('content_groups')
            ->where('tenant_id', $tenantId)
            ->where('assistant_id', $assistantId)
            ->delete();
    }

    /**
     * The groups whose assistant no longer exists, except those some member source still counts records in (a record
     * that is still there waits for the next sweep and keeps its group).
     */
    public function eraseOrphans(string $tenantId): int
    {
        $erased = 0;

        $this->ofDeletedAssistants($tenantId)->pluck('content_groups.id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->chunk(self::CHUNK)
            ->each(function ($chunk) use ($tenantId, &$erased): void {
                /** @var list<string> $ids */
                $ids   = $chunk->values()->all();
                $empty = array_keys(array_filter(
                    $this->members->countFor($tenantId, $ids),
                    static fn ($counts): bool => $counts->isEmpty(),
                ));

                if ([] !== $empty) {
                    $erased += $this->connection()->table('content_groups')
                        ->where('tenant_id', $tenantId)
                        ->whereIn('id', $empty)
                        ->delete();
                }
            });

        return $erased;
    }

    /**
     * How many groups have no assistant any more, members or not: what the sweep reports before it begins.
     */
    public function countOrphans(string $tenantId): int
    {
        return $this->ofDeletedAssistants($tenantId)->count();
    }

    private function ofDeletedAssistants(string $tenantId): QueryBuilder
    {
        return $this->connection()->table('content_groups')
            ->where('content_groups.tenant_id', $tenantId)
            ->whereNotExists(static fn (QueryBuilder $assistants): QueryBuilder => $assistants
                ->selectRaw('1')
                ->from('assistants')
                ->whereColumn('assistants.id', 'content_groups.assistant_id'));
    }

    private function connection(): ConnectionInterface
    {
        return $this->database->connection();
    }
}
