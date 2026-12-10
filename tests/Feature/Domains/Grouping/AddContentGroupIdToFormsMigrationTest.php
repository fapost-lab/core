<?php

declare(strict_types=1);

namespace Tests\Feature\Domains\Grouping;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\FeatureTestCase;

/**
 * Exercises database/migrations/tenant/2026_12_10_000001_add_content_group_id_to_forms.php directly: it already ran once
 * with the harness's tenant migrations, so down() and up() here prove the column and its index come and go together,
 * with no foreign key, on whichever engine the suite runs.
 */
final class AddContentGroupIdToFormsMigrationTest extends FeatureTestCase
{
    public function test_the_column_and_its_index_are_added_and_dropped_together_without_a_foreign_key(): void
    {
        $this->assertTrue(Schema::hasColumn('forms', 'content_group_id'));
        $this->assertContains('forms_tenant_id_content_group_id_index', $this->indexNames());
        $this->assertSame([], array_values(array_filter(
            Schema::getForeignKeys('forms'),
            static fn (array $key): bool => in_array('content_group_id', $key['columns'], true),
        )));

        $migration = $this->migration();

        $migration->down();

        $this->assertFalse(Schema::hasColumn('forms', 'content_group_id'));
        $this->assertNotContains('forms_tenant_id_content_group_id_index', $this->indexNames());

        $migration->up();

        $this->assertTrue(Schema::hasColumn('forms', 'content_group_id'));
        $this->assertContains('forms_tenant_id_content_group_id_index', $this->indexNames());
    }

    /**
     * @return list<string>
     */
    private function indexNames(): array
    {
        return array_map(static fn (array $index): string => (string) $index['name'], Schema::getIndexes('forms'));
    }

    private function migration(): Migration
    {
        /** @var Migration $migration */
        $migration = require database_path('migrations/tenant/2026_12_10_000001_add_content_group_id_to_forms.php');

        return $migration;
    }
}
