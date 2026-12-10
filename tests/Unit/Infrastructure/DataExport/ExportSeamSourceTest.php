<?php

declare(strict_types=1);

namespace Tests\Unit\Infrastructure\DataExport;

use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * What the PHPat rules cannot see: the seam's source never queries the partitioned tables by name, and writes to no
 * table but its own record.
 */
final class ExportSeamSourceTest extends TestCase
{
    public function test_the_seam_never_queries_the_partitioned_tables_itself(): void
    {
        foreach ($this->sources() as $file => $source) {
            // The catalogue names the two tables as labels of their port-backed sections; nothing may query them.
            $this->assertDoesNotMatchRegularExpression("/(table|from)\\(\\s*'(conversation_messages|flow_logs)'/", $source, $file . ' queries a partitioned table.');
        }
    }

    public function test_the_seam_writes_only_to_its_own_table(): void
    {
        foreach ($this->sources() as $file => $source) {
            $this->assertDoesNotMatchRegularExpression('/->(insert|insertGetId|insertOrIgnore|upsert|truncate)\(/', $source, $file . ' inserts rows.');
            $this->assertDoesNotMatchRegularExpression('/DB::(insert|update|delete|statement)\(/', $source, $file . ' runs a write statement.');
        }

        // Its own writes go through the model of `workspace_exports`.
        foreach ($this->sources() as $file => $source) {
            if (preg_match_all('/([A-Z]\w+)::query\(\)[^;]*->(update|delete|create)\(/s', $source, $matches)) {
                foreach ($matches[1] as $model) {
                    $this->assertSame('WorkspaceExport', $model, $file . ' writes through ' . $model);
                }
            }
        }
    }

    public function test_no_media_kind_can_take_the_directory_the_archives_live_in(): void
    {
        $this->assertNotContains('exports', array_map(static fn (\Fapost\Foundation\Media\Enums\MediaKind $kind): string => $kind->value, \Fapost\Foundation\Media\Enums\MediaKind::cases()));
    }

    /**
     * @return array<string, string>
     */
    private function sources(): array
    {
        $sources = [];

        foreach (Finder::create()->files()->name('*.php')->in(app_path('Infrastructure/DataExport')) as $file) {
            $sources[$file->getRelativePathname()] = $file->getContents();
        }

        $this->assertNotEmpty($sources);

        return $sources;
    }
}
