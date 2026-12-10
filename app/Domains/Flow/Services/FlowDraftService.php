<?php

declare(strict_types=1);

namespace App\Domains\Flow\Services;

use App\Domains\Assistant\Contracts\CurrentAssistantInterface;
use App\Domains\Audit\Contracts\AuditTrailInterface;
use App\Domains\Audit\DTOs\AuditChanges;
use App\Domains\Audit\DTOs\AuditRecord;
use App\Domains\Audit\Enums\AuditAction;
use App\Domains\Flow\Actions\CreateFlowAction;
use App\Domains\Flow\Contracts\FlowEngineInterface;
use App\Domains\Flow\Contracts\FlowTriggerRepositoryInterface;
use App\Domains\Flow\Contracts\FlowWebhookEndpointRepositoryInterface;
use App\Domains\Flow\DTOs\FlowLimitStatus;
use App\Domains\Flow\Enums\FlowKind;
use App\Domains\Flow\Enums\FlowSessionStatus;
use App\Domains\Flow\Enums\FlowTriggerType;
use App\Domains\Flow\Exceptions\FlowHasLiveSessionsException;
use App\Domains\Flow\Exceptions\FlowTemplateInUseException;
use App\Domains\Flow\Exceptions\OptimisticLockConflictException;
use App\Domains\Flow\Models\FlowDefinition;
use App\Domains\Flow\Models\FlowDraft;
use App\Domains\Flow\Models\FlowSession;
use App\Domains\Flow\Models\FlowTriggerState;
use App\Domains\Flow\Schedule\ScheduleRegistrySync;
use App\Domains\Flow\Templates\TemplateUsageFinder;
use App\Domains\Flow\Templates\TemplateUsageRepository;
use App\Domains\Grouping\Models\ContentGroup;
use App\Domains\Tenancy\Contracts\TenantContextInterface;
use Fapost\Foundation\Quota\Contracts\RecordQuotaInterface;
use Fapost\Foundation\Quota\Exceptions\RecordLimitReachedException;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;

/**
 * Writes and reads the {@see FlowDraft}s (the flows) of the current assistant.
 *
 * Every read and write is bounded by the tenant and the assistant, explicitly, because no global scope
 * does it implicitly: a flow of another assistant or tenant is "not found", never "forbidden". Creating goes
 * through {@see CreateFlowAction}, the one place that checks the tenant's flow limit. Changing a flow here touches its
 * metadata only, never the graph or the draft version, which belong to the builder.
 */
final readonly class FlowDraftService
{
    /**
     * The statuses of a session that is still going: it waits to start, is started or waiting for the contact, or is
     * paused by an operator or by a subflow. Deleting the flow cancels a root `pending` run (a schedule's, not started
     * yet) instead of being held back by it; a session in any other of these statuses holds the delete back. Finished
     * ones (completed, ended, failed, cancelled, expired, terminated) do not.
     *
     * @var list<FlowSessionStatus>
     */
    public const array LIVE_SESSION_STATUSES = [
        FlowSessionStatus::Pending,
        FlowSessionStatus::Active,
        FlowSessionStatus::WaitingInput,
        FlowSessionStatus::Paused,
        FlowSessionStatus::PausedSubflow,
    ];

    /**
     * @param  ConnectionResolverInterface  $db  asked for its connection at the moment it writes, never kept: a tenant
     *                                         switch moves the default connection the models write through, and a
     *                                         transaction on a connection taken when this is built — before the
     *                                         switch, in a queue job — would not cover them
     */
    public function __construct(
        private TenantContextInterface $tenants,
        private CurrentAssistantInterface $assistant,
        private RecordQuotaInterface $recordQuota,
        private CreateFlowAction $createFlow,
        private AuditTrailInterface $audit,
        private TemplateUsageFinder $templateUsages,
        private TemplateUsageRepository $templateIndex,
        private FlowWebhookEndpointRepositoryInterface $webhookEndpoints,
        private ScheduleRegistrySync $scheduleRegistry,
        private FlowTriggerRepositoryInterface $triggers,
        private ConnectionResolverInterface $db,
    ) {
    }

    /**
     * The flows (or the templates) of the current assistant for the list: with their trigger and group, the highest active published
     * version (`published_version`), the group's name (`group_name`, to sort by) and whether a live trigger is paused
     * (`has_paused_trigger`).
     *
     * @return Builder<FlowDraft>
     */
    public function query(FlowKind $kind = FlowKind::Flow): Builder
    {
        return $this->scoped()
            ->where('flow_drafts.kind', $kind->value)
            ->with('triggerRows')
            ->addSelect([
                'published_version' => FlowDefinition::query()
                    ->selectRaw('MAX(version)')
                    ->whereColumn('flow_id', 'flow_drafts.flow_id')
                    ->where('is_active', true),
                'group_name' => ContentGroup::query()
                    ->select('name')
                    ->whereColumn('content_groups.id', 'flow_drafts.content_group_id'),
                // 1 when a live trigger of the flow is paused by the run rate breaker, null otherwise. A message trigger
                // never asks admission: a pause left on a trigger a publish turned into one is not shown.
                'has_paused_trigger' => FlowTriggerState::query()
                    ->selectRaw('1')
                    ->join('flow_triggers', 'flow_triggers.id', '=', 'flow_trigger_states.trigger_id')
                    ->whereColumn('flow_triggers.flow_id', 'flow_drafts.flow_id')
                    ->where('flow_triggers.type', '!=', FlowTriggerType::Message->value)
                    ->whereNotNull('flow_trigger_states.paused_at')
                    ->limit(1),
            ]);
    }

    /**
     * @throws ModelNotFoundException when the id is not a flow (or, for `Template`, a template) of the current assistant
     */
    public function findForAssistant(string $id, FlowKind $kind = FlowKind::Flow): FlowDraft
    {
        if (! Str::isUuid($id)) {
            throw (new ModelNotFoundException())->setModel(FlowDraft::class, [$id]);
        }

        return $this->scoped()->where('flow_drafts.kind', $kind->value)->with('assistant')->whereKey($id)->firstOrFail();
    }

    /**
     * An unsaved flow of the current assistant, to ask the policy about abilities that need a record (`update`,
     * `delete`) when only the screen's own answer is wanted. The policies look at the record's assistant, so it is set.
     */
    public function abilityProbe(): FlowDraft
    {
        return FlowDraft::query()->getModel()->newInstance()->setRelation('assistant', $this->assistant->get());
    }

    /**
     * The names of the current assistant's flows with these ids, in one query, whatever their kind; a flow that is not
     * the assistant's or is gone is missing from the answer.
     *
     * @param  list<string>  $flowIds
     *
     * @return array<string, string>  flow id => name
     */
    public function namesByFlowId(array $flowIds): array
    {
        if ([] === $flowIds) {
            return [];
        }

        return $this->scoped()
            ->whereIn('flow_drafts.flow_id', $flowIds)
            ->pluck('flow_drafts.name', 'flow_drafts.flow_id')
            ->map(static fn (mixed $name): string => (string) $name)
            ->all();
    }

    /**
     * Keeps the flows of one group. Anything that is not a group id is no filter at all.
     *
     * @param  Builder<FlowDraft>  $query
     *
     * @return bool whether the filter was applied
     */
    public function filterByGroup(Builder $query, string $groupId): bool
    {
        if (! Str::isUuid($groupId)) {
            return false;
        }

        $query->where('flow_drafts.content_group_id', $groupId);

        return true;
    }

    /**
     * Keeps the active (`1`) or the inactive (`0`) flows. Any other value is no filter at all.
     *
     * @param  Builder<FlowDraft>  $query
     *
     * @return bool whether the filter was applied
     */
    public function filterByActive(Builder $query, string $active): bool
    {
        if ('1' !== $active && '0' !== $active) {
            return false;
        }

        $query->where('flow_drafts.is_active', '1' === $active);

        return true;
    }

    /**
     * Gathers the flows of a group next to each other, groups by name, flows without a group (or whose group is gone) last. The list's own sort
     * orders the flows inside a group.
     *
     * @param  Builder<FlowDraft>  $query
     */
    public function orderByGroup(Builder $query): void
    {
        // A flow whose group is gone (the column has no foreign key) counts as having none. An explicit CASE: where
        // NULLs sort differs between Postgres and SQLite.
        $exists = 'EXISTS (SELECT 1 FROM content_groups WHERE content_groups.id = flow_drafts.content_group_id)';

        $query->orderByRaw("CASE WHEN {$exists} THEN 0 ELSE 1 END")
            ->orderBy('group_name')
            ->orderByRaw("CASE WHEN {$exists} THEN flow_drafts.content_group_id END");
    }

    /**
     * Where the tenant stands against its flow limit (the count is tenant-wide, not per assistant).
     */
    public function limit(): FlowLimitStatus
    {
        $current = FlowDraft::countForLimit();

        return new FlowLimitStatus(
            current: $current,
            limit: $this->recordQuota->limit(FlowDraft::LIMIT_KEY),
            reached: ! $this->recordQuota->canCreate(FlowDraft::LIMIT_KEY, $current),
        );
    }

    /**
     * Creates a flow seeded with an `end` node (or a template seeded with one output), for the current assistant.
     * Templates count under the same flow limit.
     *
     * @param  array{name: string, content_group_id?: string|null, description?: string|null, is_public?: bool, logging_enabled?: bool, expression_engine?: string}  $data
     *
     * @throws RecordLimitReachedException when the tenant is at its flow limit
     */
    public function create(array $data, FlowKind $kind = FlowKind::Flow): FlowDraft
    {
        return $this->db->connection()->transaction(function () use ($data, $kind): FlowDraft {
            $flow = $this->createFlow->execute([
                ...$data,
                'kind'         => $kind,
                'assistant_id' => (string) $this->assistant->get()->getKey(),
            ]);

            $this->audit->record(new AuditRecord(
                action: AuditAction::FlowCreated,
                subject: $flow,
                subjectLabel: $flow->name,
                assistantId: $flow->assistant_id,
                changes: AuditChanges::created(self::auditValues($flow)),
            ));

            return $flow;
        });
    }

    /**
     * Changes what the list and the form show; the graph and the draft version stay as they are.
     *
     * Without `expression_engine` the flow keeps its engine; a new one applies from the next publish, and the versions
     * published before keep theirs.
     *
     * @param  array{name: string, content_group_id?: string|null, description?: string|null, is_public: bool, logging_enabled: bool, expression_engine?: string}  $data
     */
    public function update(FlowDraft $flow, array $data): FlowDraft
    {
        $this->db->connection()->transaction(function () use ($flow, $data): void {
            $attributes = [
                'name'             => $data['name'],
                'content_group_id' => $data['content_group_id'] ?? null,
                'description'      => $data['description'] ?? null,
                'is_public'        => $data['is_public'],
                'logging_enabled'  => $data['logging_enabled'],
            ];

            if (array_key_exists('expression_engine', $data)) {
                $attributes['expression_engine'] = $data['expression_engine'];
            }

            $flow->update($attributes);

            $this->recordUpdated($flow);
        });

        return $flow;
    }

    /**
     * Files the flow (or the template) in a group, or takes it out of one (`null`).
     */
    public function moveToGroup(FlowDraft $draft, ?string $groupId): FlowDraft
    {
        $this->db->connection()->transaction(function () use ($draft, $groupId): void {
            $draft->update(['content_group_id' => $groupId]);

            $this->recordUpdated($draft);
        });

        return $draft;
    }

    /**
     * Sets the state asked for; asking for the state a flow is already in changes nothing.
     */
    public function setActive(FlowDraft $flow, bool $active): FlowDraft
    {
        if ($flow->is_active !== $active) {
            $this->db->connection()->transaction(function () use ($flow, $active): void {
                $flow->update(['is_active' => $active]);

                $this->recordUpdated($flow);
            });
        }

        return $flow;
    }

    /**
     * Whether a session of the flow, on any of its published versions, is still going.
     */
    public function hasLiveSessions(FlowDraft $flow): bool
    {
        return $this->sessionsOf($flow)
            ->whereIn('status', array_map(static fn (FlowSessionStatus $status): string => $status->value, self::LIVE_SESSION_STATUSES))
            ->exists();
    }

    /**
     * Deletes the draft only; its published versions, triggers and finished sessions stay, as they did in Filament.
     * A deleted flow no longer counts as a user of the templates it carries, so they can be deleted and are not
     * republished into it.
     *
     * A run that has not started yet — a schedule's `pending` run, waiting for its start job — does not hold the delete
     * back: it is cancelled in the same transaction, so a frequent schedule never makes its flow undeletable and the
     * start job finds nothing to start. A run that has started does hold it back.
     *
     * The flow's schedules stop first, before the pending runs are read: the write locks their rows, so a slot claim
     * still in flight either committed before it, and its run is there to be cancelled, or comes after and finds its
     * slot gone. A refused delete rolls the stop back with the rest.
     *
     * @throws FlowHasLiveSessionsException when a session of the flow is still going
     * @throws FlowTemplateInUseException when the flow is a template placed in another flow (published or draft)
     */
    public function delete(FlowDraft $flow): void
    {
        if ($flow->isTemplate() && $this->templateUsages->isUsed($flow)) {
            throw new FlowTemplateInUseException($flow->flow_id);
        }

        $this->db->connection()->transaction(function () use ($flow): void {
            // A schedule of a flow nobody can publish again would come due every minute for ever: it stops here, and
            // leaves the landlord registry after the commit.
            $schedules = $this->triggers->stopSchedules($flow->flow_id);

            if ([] !== $schedules) {
                $this->scheduleRegistry->syncAfterCommit((string) $flow->tenant_id, $schedules);
            }

            $this->cancelRunsNotStarted($flow);

            // Checked after the cancel, in its transaction: a run whose start won the race is live and refuses the
            // delete, and the refusal rolls the cancel back.
            if ($this->hasLiveSessions($flow)) {
                throw new FlowHasLiveSessionsException($flow->flow_id);
            }

            $flow->delete();

            $this->templateIndex->forgetHost($flow->flow_id);

            // The flow's live trigger rows stay (adr-20261119-flow-triggers-in-definition-live-on-publish), but a webhook
            // URL is a secret held by an outside system: with the draft gone nobody could rotate or revoke it.
            $this->webhookEndpoints->deleteForFlow($flow->flow_id);

            $this->audit->record(new AuditRecord(
                action: AuditAction::FlowDeleted,
                subject: $flow,
                subjectLabel: $flow->name,
                assistantId: $flow->assistant_id,
            ));
        });
    }

    /**
     * Deletes the listed flows (or templates) of the current assistant one by one, with the guards of {@see delete()}:
     * a flow with live sessions or a template in use is skipped and counted, not deleted. Other ids are ignored.
     *
     * @param  list<string>  $ids
     *
     * @return array{deleted: int, blocked: int}
     */
    public function deleteMany(array $ids, FlowKind $kind = FlowKind::Flow): array
    {
        $ids    = array_values(array_filter($ids, static fn (string $id): bool => Str::isUuid($id)));
        $result = ['deleted' => 0, 'blocked' => 0];

        if ([] === $ids) {
            return $result;
        }

        foreach ($this->scoped()->where('flow_drafts.kind', $kind->value)->whereKey($ids)->get() as $flow) {
            try {
                $this->delete($flow);
                ++$result['deleted'];
            } catch (FlowHasLiveSessionsException|FlowTemplateInUseException) {
                ++$result['blocked'];
            }
        }

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    private static function auditValues(FlowDraft $flow): array
    {
        return [
            'name'             => $flow->name,
            'content_group_id' => $flow->content_group_id,
            'is_public'        => $flow->is_public,
        ];
    }

    /**
     * Cancels the flow's runs still `pending` (only a schedule creates one). Each is written under its optimistic lock,
     * so a start job that activates it at the same moment either wins and leaves it live, or loses: it sees the run
     * cancelled and starts nothing ({@see FlowEngineInterface::activate()} answers that it did not activate it).
     *
     * @throws FlowHasLiveSessionsException when a run's start got there first
     */
    private function cancelRunsNotStarted(FlowDraft $flow): void
    {
        $pending = $this->sessionsOf($flow)
            ->where('status', FlowSessionStatus::Pending->value)
            ->whereNull('parent_session_id')
            ->get();

        foreach ($pending as $run) {
            try {
                $run->saveWithOptimisticLock(['status' => FlowSessionStatus::Cancelled, 'segment_id' => null]);
            } catch (OptimisticLockConflictException) {
                throw new FlowHasLiveSessionsException($flow->flow_id);
            }
        }
    }

    /**
     * The sessions of the flow, on any of its published versions, in its tenant.
     *
     * @return Builder<FlowSession>
     */
    private function sessionsOf(FlowDraft $flow): Builder
    {
        return FlowSession::query()
            ->where('tenant_id', $flow->tenant_id)
            ->whereIn('flow_definition_id', FlowDefinition::query()->select('id')->where('flow_id', $flow->flow_id));
    }

    /**
     * Records what the last save of the flow changed. Only metadata is named: the graph and the draft version belong
     * to the builder and are never recorded (publishing is). The description is free text, so it is a marker.
     */
    private function recordUpdated(FlowDraft $flow): void
    {
        $changes = AuditChanges::ofSavedModel(
            $flow,
            ['name', 'content_group_id', 'is_public', 'is_active', 'logging_enabled', 'expression_engine'],
            ['description'],
        );

        if ($changes->isEmpty()) {
            return;
        }

        $this->audit->record(new AuditRecord(
            action: AuditAction::FlowUpdated,
            subject: $flow,
            subjectLabel: $flow->name,
            assistantId: $flow->assistant_id,
            changes: $changes,
        ));
    }

    /**
     * @return Builder<FlowDraft>
     */
    private function scoped(): Builder
    {
        return FlowDraft::query()
            ->where('flow_drafts.tenant_id', $this->tenants->get()->getId())
            ->where('flow_drafts.assistant_id', (string) $this->assistant->get()->getKey());
    }
}
