<?php

declare(strict_types=1);

namespace App\Domains\Grouping\Services;

use App\Domains\Assistant\Contracts\CurrentAssistantInterface;
use App\Domains\Audit\Contracts\AuditTrailInterface;
use App\Domains\Audit\DTOs\AuditChanges;
use App\Domains\Audit\DTOs\AuditRecord;
use App\Domains\Audit\Enums\AuditAction;
use App\Domains\Grouping\DTOs\GroupMemberCounts;
use App\Domains\Grouping\Exceptions\ContentGroupNotEmptyException;
use App\Domains\Grouping\Models\ContentGroup;
use App\Domains\Tenancy\Contracts\TenantContextInterface;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;

/**
 * Writes and reads the {@see ContentGroup}s of the current assistant.
 *
 * A group belongs to one assistant of one tenant, and every read and write is bounded by both: a group of another
 * assistant or tenant is "not found", never "forbidden". No global scope bounds a query implicitly, so the bounds are
 * explicit here. A group that still holds records cannot be deleted: the members' `content_group_id` columns have no
 * foreign key to catch it, so the guard asks every registered member source ({@see GroupMembers}), under a lock on the
 * group's row.
 */
final readonly class ContentGroupService
{
    /**
     * @param  ConnectionResolverInterface  $db  asked for its connection at the moment it writes, never kept: a tenant
     *                                         switch moves the default connection the models write through, and a
     *                                         transaction on a connection taken when this is built — before the
     *                                         switch, in a queue job — would not cover them
     */
    public function __construct(
        private TenantContextInterface $tenants,
        private CurrentAssistantInterface $assistant,
        private AuditTrailInterface $audit,
        private ConnectionResolverInterface $db,
        private GroupMembers $members,
    ) {
    }

    /**
     * The groups of the current assistant, for a list to filter, sort and page.
     *
     * @return Builder<ContentGroup>
     */
    public function query(): Builder
    {
        return ContentGroup::query()
            ->where('tenant_id', $this->tenantId())
            ->where('assistant_id', $this->assistantId());
    }

    /**
     * @throws ModelNotFoundException when the id is not a group of the current assistant
     */
    public function findForAssistant(string $id): ContentGroup
    {
        if (! Str::isUuid($id)) {
            throw (new ModelNotFoundException())->setModel(ContentGroup::class, [$id]);
        }

        return $this->query()->whereKey($id)->firstOrFail();
    }

    /**
     * Every group of the assistant by name, for a select.
     *
     * @return list<array{id: string, name: string}>
     */
    public function options(): array
    {
        return $this->query()
            ->orderBy('name')
            ->orderBy('id')
            ->get(['id', 'name'])
            ->map(static fn (ContentGroup $group): array => ['id' => (string) $group->getKey(), 'name' => $group->name])
            ->values()
            ->all();
    }

    /**
     * @param  array{name: string}  $data
     */
    public function create(array $data): ContentGroup
    {
        return $this->db->connection()->transaction(function () use ($data): ContentGroup {
            $group = ContentGroup::query()->create([
                'tenant_id'    => $this->tenantId(),
                'assistant_id' => $this->assistantId(),
                'name'         => $data['name'],
            ]);

            $this->audit->record(new AuditRecord(
                action: AuditAction::ContentGroupCreated,
                subject: $group,
                subjectLabel: $group->name,
                assistantId: $group->assistant_id,
                changes: AuditChanges::created(['name' => $group->name]),
            ));

            return $group;
        });
    }

    /**
     * @param  array{name: string}  $data
     */
    public function update(ContentGroup $group, array $data): ContentGroup
    {
        $this->db->connection()->transaction(function () use ($group, $data): void {
            $group->update(['name' => $data['name']]);

            $changes = AuditChanges::ofSavedModel($group, ['name']);

            if ($changes->isEmpty()) {
                return;
            }

            $this->audit->record(new AuditRecord(
                action: AuditAction::ContentGroupUpdated,
                subject: $group,
                subjectLabel: $group->name,
                assistantId: $group->assistant_id,
                changes: $changes,
            ));
        });

        return $group;
    }

    /**
     * The group's row is locked and its members are counted inside the same transaction. A member filed in the group
     * at this very moment is not stopped (a member writes its id without locking the group): the lock narrows that
     * race, it does not close it, and the leftover id reads as "no group" wherever it is shown.
     *
     * @throws ContentGroupNotEmptyException when the group still holds records
     * @throws ModelNotFoundException when the group was deleted since it was read: nothing is deleted or recorded, and
     *                                the caller learns it did not delete it
     */
    public function delete(ContentGroup $group): void
    {
        $this->db->connection()->transaction(function () use ($group): void {
            $locked = ContentGroup::query()
                ->where('tenant_id', $this->tenantId())
                ->whereKey($group->getKey())
                ->lockForUpdate()
                ->first();

            if (null === $locked) {
                throw (new ModelNotFoundException())->setModel(ContentGroup::class, [(string) $group->getKey()]);
            }

            $groupId = (string) $locked->getKey();
            $counts  = $this->members->countFor($this->tenantId(), [$groupId])[$groupId] ?? new GroupMemberCounts();

            if (! $counts->isEmpty()) {
                throw new ContentGroupNotEmptyException($groupId, $counts);
            }

            $locked->delete();

            $this->audit->record(new AuditRecord(
                action: AuditAction::ContentGroupDeleted,
                subject: $locked,
                subjectLabel: $locked->name,
                assistantId: $locked->assistant_id,
            ));
        });
    }

    /**
     * Deletes the listed groups of the current assistant one by one, with the guard of {@see delete()}: a group that
     * still holds records is skipped and counted, not deleted. Other ids are ignored, and so is a group deleted by someone
     * else between the read and its own delete: it is counted neither as deleted nor as blocked.
     *
     * @param  list<string>  $ids
     *
     * @return array{deleted: int, blocked: int}
     */
    public function deleteMany(array $ids): array
    {
        $ids    = array_values(array_filter($ids, static fn (string $id): bool => Str::isUuid($id)));
        $result = ['deleted' => 0, 'blocked' => 0];

        if ([] === $ids) {
            return $result;
        }

        foreach ($this->query()->whereKey($ids)->get() as $group) {
            try {
                $this->delete($group);
                ++$result['deleted'];
            } catch (ContentGroupNotEmptyException) {
                ++$result['blocked'];
            } catch (ModelNotFoundException) {
                continue;
            }
        }

        return $result;
    }

    private function tenantId(): string
    {
        return $this->tenants->get()->getId();
    }

    private function assistantId(): string
    {
        return (string) $this->assistant->get()->getKey();
    }
}
