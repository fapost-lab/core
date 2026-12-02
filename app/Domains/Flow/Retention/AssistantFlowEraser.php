<?php

declare(strict_types=1);

namespace App\Domains\Flow\Retention;

use App\Domains\Flow\Contracts\FlowTriggerRepositoryInterface;
use App\Domains\Flow\Contracts\FlowWebhookEndpointRepositoryInterface;
use App\Domains\Flow\Enums\FlowSessionStatus;
use App\Domains\Flow\Models\FlowDefinition;
use App\Domains\Flow\Models\FlowSession;
use App\Domains\Flow\Schedule\ScheduleRegistrySync;
use Closure;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use LogicException;

/**
 * Takes a deleted assistant's flows out of service and then erases them: drafts, published versions, live triggers
 * (with their run state), webhook addresses, persistent buttons of those versions and the assistant's flow groups.
 *
 * {@see self::stop()} runs inside the transaction that deletes the assistant, before its row goes: from that commit no
 * trigger of the assistant fires — its rows are switched off, its schedules leave the landlord registry after the
 * commit, its webhook addresses are gone and its scheduled runs that have not started are cancelled. It names the
 * flows the erasure must reach later, while `flow_drafts.assistant_id` still says whose they are.
 *
 * {@see self::erase()} deletes the named flows, one transaction a batch, every query bound to the tenant and to the
 * named flow ids; a repeated batch finds nothing left. A published version a row of {@see FlowVersionPruner::HOLDERS}
 * still points at (a flow session: its foreign key restricts the delete) is kept and counted; the assistant's own
 * sessions are erased before this step. Triggers and webhook addresses are written through their repositories.
 */
final readonly class AssistantFlowEraser
{
    public function __construct(
        private ConnectionResolverInterface $database,
        private FlowTriggerRepositoryInterface $triggers,
        private FlowWebhookEndpointRepositoryInterface $webhookEndpoints,
        private ScheduleRegistrySync $schedules,
    ) {
    }

    /**
     * @return list<string> the flow ids of the assistant: its drafts' and its live triggers'
     */
    public function stop(string $tenantId, string $assistantId): array
    {
        $connection = $this->connection();

        $flowIds = array_values(array_unique([
            ...$this->ids($connection->table('flow_drafts')->where('tenant_id', $tenantId)->where('assistant_id', $assistantId), 'flow_id'),
            ...$this->ids($connection->table('flow_triggers')->where('tenant_id', $tenantId)->where('assistant_id', $assistantId), 'flow_id'),
        ]));

        // First: the update waits for a schedule slot claim in flight, so its pending run is there to be cancelled.
        $triggerIds = $this->triggers->stopForAssistant($tenantId, $assistantId);

        $this->takeOutOfService(
            $tenantId,
            $triggerIds,
            $flowIds,
            static fn (QueryBuilder $sessions): QueryBuilder => $sessions->where('assistant_id', $assistantId),
        );

        return $flowIds;
    }

    /**
     * Takes the given flows out of service by their ids, for flows whose assistant was deleted before
     * {@see self::stop()} ran at deletion: the same switch-off, applied to the flows' own triggers, webhook addresses
     * and scheduled runs that have not started. Runs inside the caller's transaction.
     *
     * @param  list<string>  $flowIds
     */
    public function stopFlows(string $tenantId, array $flowIds): void
    {
        if ([] === $flowIds) {
            return;
        }

        $triggerIds = $this->triggers->stopForFlows($tenantId, $flowIds);

        $this->takeOutOfService(
            $tenantId,
            $triggerIds,
            $flowIds,
            // Only runs with no assistant: a living assistant's pending run on such a flow is its own and is not cancelled.
            static fn (QueryBuilder $sessions): QueryBuilder => $sessions->whereNull('assistant_id')->whereIn('flow_definition_id', static fn (QueryBuilder $versions): QueryBuilder => $versions
                ->select('id')
                ->from('flow_definitions')
                ->where('tenant_id', $tenantId)
                ->whereIn('flow_id', $flowIds)),
        );
    }

    /**
     * @param  list<string>  $flowIds
     */
    public function erase(string $tenantId, array $flowIds): ErasedFlows
    {
        if ([] === $flowIds) {
            return ErasedFlows::none();
        }

        $connection = $this->connection();

        return $connection->transaction(function () use ($connection, $tenantId, $flowIds): ErasedFlows {
            $triggers = $this->triggers->deleteForFlows($tenantId, $flowIds);
            $this->webhookEndpoints->deleteForFlows($tenantId, $flowIds);

            $definitionIds = $this->ids(
                $connection->table('flow_definitions')->where('tenant_id', $tenantId)->whereIn('flow_id', $flowIds),
                'id',
            );

            // The versions no session runs: their persistent buttons go first (they would hold the version back and
            // re-enter a flow that is gone); a kept version keeps its buttons for the session still running it.
            $unused = $this->ids(
                $this->unheld(
                    $connection->table('flow_definitions')->where('tenant_id', $tenantId)->whereIn('flow_id', $flowIds),
                    [FlowSession::class],
                ),
                'id',
            );

            if ([] !== $unused) {
                $connection->table('persistent_inline_buttons')->where('tenant_id', $tenantId)->whereIn('flow_definition_id', $unused)->delete();
            }

            // Re-checked against every holder version retention knows, under a lock, as FlowVersionPruner deletes.
            $doomedQuery = FlowDefinition::query()->where('tenant_id', $tenantId)->whereIn('id', $unused);
            $this->unheld($doomedQuery->getQuery(), FlowVersionPruner::HOLDERS);
            $doomed = [] === $unused ? [] : $doomedQuery->lockForUpdate()->get()->all();

            // As models: Media drops the versions' file references; the database cascades call-graph edges and
            // template usages.
            foreach ($doomed as $definition) {
                if (true !== $definition->delete()) {
                    throw new LogicException('A flow version of an erased assistant could not be deleted; rolled back.');
                }
            }

            $drafts = $connection->table('flow_drafts')->where('tenant_id', $tenantId)->whereIn('flow_id', $flowIds)->delete();

            return new ErasedFlows(
                drafts: $drafts,
                definitions: count($doomed),
                definitionsKept: count($definitionIds) - count($doomed),
                triggers: $triggers,
            );
        });
    }

    /**
     * The flow groups whose assistant no longer exists (an anti-join on the assistants' primary key, in the tenant),
     * once the drafts of deleted assistants are gone. A group of a living assistant is never touched.
     */
    public function eraseOrphanGroups(string $tenantId): int
    {
        return $this->connection()->table('flow_groups')
            ->where('tenant_id', $tenantId)
            ->whereNotExists(static fn (QueryBuilder $assistants): QueryBuilder => $assistants
                ->selectRaw('1')
                ->from('assistants')
                ->whereColumn('assistants.id', 'flow_groups.assistant_id'))
            // A draft that is still there (its flow waits for the next sweep) keeps its group.
            ->whereNotExists(static fn (QueryBuilder $drafts): QueryBuilder => $drafts
                ->selectRaw('1')
                ->from('flow_drafts')
                ->whereColumn('flow_drafts.flow_group_id', 'flow_groups.id'))
            ->delete();
    }

    /**
     * The assistant's flow groups, once its drafts are gone.
     */
    public function eraseGroups(string $tenantId, string $assistantId): int
    {
        return $this->connection()->table('flow_groups')
            ->where('tenant_id', $tenantId)
            ->where('assistant_id', $assistantId)
            ->delete();
    }

    /**
     * What both stops share: the landlord registry forgets the schedules after the commit, the flows' webhook
     * addresses go, and a scheduled run not started yet is cancelled (the version bump makes a start job that read it
     * lose its optimistic lock). `$sessionScope` narrows `flow_sessions` to the runs of the stopped flows.
     *
     * @param  list<string>  $triggerIds
     * @param  list<string>  $flowIds
     * @param  Closure(QueryBuilder): QueryBuilder  $sessionScope
     */
    private function takeOutOfService(string $tenantId, array $triggerIds, array $flowIds, Closure $sessionScope): void
    {
        $this->schedules->syncAfterCommit($tenantId, $triggerIds);
        $this->webhookEndpoints->deleteForFlows($tenantId, $flowIds);

        $connection = $this->connection();

        $sessionScope(
            $connection->table('flow_sessions')
                ->where('tenant_id', $tenantId)
                ->where('status', FlowSessionStatus::Pending->value)
                ->whereNull('parent_session_id'),
        )->update([
            'status'     => FlowSessionStatus::Cancelled->value,
            'segment_id' => null,
            'version'    => $connection->raw('version + 1'),
            'updated_at' => now(),
        ]);
    }

    /**
     * Narrows a `flow_definitions` query to the versions no row of the given holders points at.
     *
     * @param  list<class-string<Model>>  $holders
     */
    private function unheld(QueryBuilder $query, array $holders): QueryBuilder
    {
        foreach ($holders as $holder) {
            $query->whereNotExists(static fn (QueryBuilder $rows): QueryBuilder => $rows
                ->selectRaw('1')
                ->from((new $holder())->getTable())
                ->whereColumn('flow_definition_id', 'flow_definitions.id'));
        }

        return $query;
    }

    /**
     * @return list<string>
     */
    private function ids(QueryBuilder $query, string $column): array
    {
        /** @var list<string> $ids */
        $ids = $query->pluck($column)->map(static fn (mixed $id): string => mb_strtolower((string) $id))->all();

        return $ids;
    }

    private function connection(): ConnectionInterface
    {
        // Resolved on every call: the default connection follows the tenant switch of the running job.
        return $this->database->connection();
    }
}
