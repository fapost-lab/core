<?php

declare(strict_types=1);

namespace Tests\Feature\Domains\Grouping;

use App\Domains\Assistant\Contracts\CurrentAssistantInterface;
use App\Domains\Assistant\Models\Assistant;
use App\Domains\Audit\Models\ActivityEntry;
use App\Domains\Grouping\Contracts\GroupMembersInterface;
use App\Domains\Grouping\Models\ContentGroup;
use App\Domains\Grouping\Services\ContentGroupService;
use App\Domains\Grouping\Services\GroupMembers;
use App\Domains\Tenancy\Contracts\TenantContextInterface;
use App\Domains\Tenancy\Models\Tenant;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Tests\Feature\FeatureTestCase;

/**
 * A group deleted by someone else between the read and the delete: the delete reports it as not found instead of
 * success, and a bulk delete counts it neither as deleted nor as blocked.
 */
final class ContentGroupServiceTest extends FeatureTestCase
{
    private const string TENANT_ID = '00000000-0000-0000-0000-000000000001';

    private Assistant $assistant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->make(TenantContextInterface::class)->set(Tenant::query()->firstOrFail());
        $this->assistant = Assistant::factory()->create(['tenant_id' => self::TENANT_ID]);
        $this->app->make(CurrentAssistantInterface::class)->set($this->assistant);
    }

    public function test_deleting_a_group_that_is_already_gone_is_not_found_and_records_nothing(): void
    {
        $group = $this->group('Gone');
        ContentGroup::query()->whereKey($group->getKey())->delete();

        try {
            $this->app->make(ContentGroupService::class)->delete($group);
            $this->fail('A group that is already gone was reported as deleted.');
        } catch (ModelNotFoundException $exception) {
            $this->assertSame(ContentGroup::class, $exception->getModel());
        }

        $this->assertSame(0, ActivityEntry::query()->where('description', 'flow_group.deleted')->count());
    }

    public function test_a_bulk_delete_does_not_count_a_group_someone_else_deleted_meanwhile(): void
    {
        $first  = $this->group('First');
        $second = $this->group('Second');

        // Stands in for a second operator: the first group's guard question deletes whichever group is not asked about.
        $this->app->scoped(GroupMembers::class, static fn (): GroupMembers => new GroupMembers([
            new class () implements GroupMembersInterface {
                private bool $done = false;

                public function kinds(): array
                {
                    return ['things'];
                }

                public function countByGroup(string $tenantId, array $groupIds): array
                {
                    if (! $this->done) {
                        $this->done = true;
                        ContentGroup::query()->whereKeyNot($groupIds)->delete();
                    }

                    return [];
                }
            },
        ]));

        $result = $this->app->make(ContentGroupService::class)->deleteMany([(string) $first->getKey(), (string) $second->getKey()]);

        $this->assertSame(['deleted' => 1, 'blocked' => 0], $result);
        $this->assertModelMissing($first);
        $this->assertModelMissing($second);
        $this->assertSame(1, ActivityEntry::query()->where('description', 'flow_group.deleted')->count());
    }

    private function group(string $name): ContentGroup
    {
        return ContentGroup::query()->create([
            'tenant_id'    => self::TENANT_ID,
            'assistant_id' => $this->assistant->getKey(),
            'name'         => $name,
        ]);
    }
}
