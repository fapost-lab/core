<?php

declare(strict_types=1);

namespace Tests\Feature\Domains\Grouping;

use App\Domains\Assistant\Models\Assistant;
use App\Domains\Flow\Models\FlowDraft;
use App\Domains\Grouping\Models\ContentGroup;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\FeatureTestCase;

/**
 * Exercises database/migrations/tenant/2026_12_09_000001_move_flow_groups_to_content_groups.php directly: it already
 * ran once with the harness's tenant migrations, so down() and up() here prove that the rename keeps the rows, the
 * drafts' bindings and the indexes in both directions, on whichever engine the suite runs.
 */
final class MoveFlowGroupsToContentGroupsMigrationTest extends FeatureTestCase
{
    public function test_the_rename_keeps_the_rows_the_bindings_and_the_indexes_both_ways(): void
    {
        $assistant = Assistant::factory()->create();
        $group     = ContentGroup::query()->create([
            'tenant_id'    => $assistant->tenant_id,
            'assistant_id' => $assistant->getKey(),
            'name'         => 'Kept',
        ]);
        FlowDraft::factory()->create(['assistant_id' => $assistant->getKey(), 'content_group_id' => $group->getKey()]);

        $migration = $this->migration();

        $migration->down();

        $this->assertFalse(Schema::hasTable('content_groups'));
        $this->assertSame(['Kept'], DB::table('flow_groups')->pluck('name')->all());
        $this->assertSame([(string) $group->getKey()], DB::table('flow_drafts')->pluck('flow_group_id')->all());
        $this->assertContains('flow_groups_tenant_id_assistant_id_index', $this->indexNames('flow_groups'));
        $this->assertContains('flow_drafts_tenant_id_flow_group_id_index', $this->indexNames('flow_drafts'));

        $migration->up();

        $this->assertFalse(Schema::hasTable('flow_groups'));
        $this->assertSame(['Kept'], ContentGroup::query()->pluck('name')->all());
        $this->assertSame([(string) $group->getKey()], FlowDraft::query()->pluck('content_group_id')->all());
        $this->assertContains('content_groups_tenant_id_assistant_id_index', $this->indexNames('content_groups'));
        $this->assertContains('flow_drafts_tenant_id_content_group_id_index', $this->indexNames('flow_drafts'));
        $this->assertNotContains('flow_drafts_tenant_id_flow_group_id_index', $this->indexNames('flow_drafts'));
    }

    /**
     * @return list<string>
     */
    private function indexNames(string $table): array
    {
        return array_map(static fn (array $index): string => (string) $index['name'], Schema::getIndexes($table));
    }

    private function migration(): Migration
    {
        /** @var Migration $migration */
        $migration = require database_path('migrations/tenant/2026_12_09_000001_move_flow_groups_to_content_groups.php');

        return $migration;
    }
}
