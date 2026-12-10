<?php

declare(strict_types=1);

namespace Tests\Feature\DataExport;

use App\Infrastructure\DataExport\ExportCatalog;
use Illuminate\Support\Facades\DB;

/**
 * The export's allow-list must decide the fate of every table and column of the tenant's schema. A migration that adds a
 * table or a column fails here until the catalog says whether it is exported or why it is not: a new secret column
 * can never leave in an archive by default.
 *
 * Reads the migrated schema of the connection under test: `information_schema` on PostgreSQL, SQLite's own catalog
 * elsewhere. The partitions of `conversation_messages` and `flow_logs` are not tables of their own here.
 */
final class ExportCatalogCoverageTest extends DataExportTestCase
{
    /** Tables that belong to the database engine, not to the tenant's data. */
    private const array ENGINE_TABLES = ['sqlite_sequence'];

    public function test_every_table_of_the_tenant_schema_is_exported_or_excluded_with_a_reason(): void
    {
        $catalog = $this->app->make(ExportCatalog::class);

        $this->assertSame([], $this->unclassifiedTables($catalog, $this->schema()), 'These tables are in neither the sections nor the excluded list of ExportCatalog: decide, and give a reason if excluded.');
    }

    public function test_every_column_of_an_exported_table_is_exported_or_excluded_with_a_reason(): void
    {
        $catalog = $this->app->make(ExportCatalog::class);

        $this->assertSame([], $this->unclassifiedColumns($catalog, $this->schema()), 'These columns of exported tables are neither exported nor excluded in ExportCatalog: decide, and give a reason if excluded.');
    }

    public function test_the_catalog_names_only_what_exists_and_never_both_exports_and_excludes_a_column(): void
    {
        $schema  = $this->schema();
        $catalog = $this->app->make(ExportCatalog::class);

        foreach ($catalog->sections() as $section) {
            $this->assertArrayHasKey($section->table(), $schema, "{$section->table()} is not a table.");

            foreach ($section->columns() as $column) {
                $this->assertContains($column, $schema[$section->table()], "{$section->table()}.{$column} does not exist.");
                $this->assertArrayNotHasKey($column, $section->excludedColumns(), "{$section->table()}.{$column} is both exported and excluded.");
            }
        }

        foreach (array_keys($catalog->excludedTables()) as $table) {
            $this->assertArrayHasKey($table, $schema, "Excluded table {$table} does not exist.");
        }

        $exported = array_map(static fn ($section): string => $section->table(), $catalog->sections());

        $this->assertSame([], array_values(array_intersect($exported, array_keys($catalog->excludedTables()))));
        $this->assertSame(array_values(array_unique($exported)), $exported, 'A table has two sections.');
    }

    public function test_the_check_fires_on_a_new_table_and_a_new_column(): void
    {
        $catalog = $this->app->make(ExportCatalog::class);
        $schema  = $this->schema();

        $schema['brand_new_table'] = ['id'];
        $schema['contacts'][]      = 'brand_new_secret';
        $schema['channels'][]      = 'brand_new_token';

        $this->assertSame(['brand_new_table'], $this->unclassifiedTables($catalog, $schema));
        $this->assertSame(['channels.brand_new_token', 'contacts.brand_new_secret'], $this->unclassifiedColumns($catalog, $schema));
    }

    public function test_secret_columns_are_excluded_and_never_exported(): void
    {
        $sections = [];

        foreach ($this->app->make(ExportCatalog::class)->sections() as $section) {
            $sections[$section->table()] = $section;
        }

        foreach ([
            'channels'               => ['token', 'secret_token', 'webhook_public_hash', 'config'],
            'flow_webhook_endpoints' => ['token', 'secret'],
            'flow_questions'         => ['token'],
            'users'                  => ['password', 'remember_token'],
        ] as $table => $secrets) {
            foreach ($secrets as $column) {
                $this->assertNotContains($column, $sections[$table]->columns(), "{$table}.{$column} must not be exported.");
                $this->assertArrayHasKey($column, $sections[$table]->excludedColumns());
                $this->assertNotSame('', $sections[$table]->excludedColumns()[$column], 'An exclusion carries its reason.');
            }
        }

        $excluded = array_keys($this->app->make(ExportCatalog::class)->excludedTables());

        foreach (['credentials', 'credential_oauth_grants', 'api_tokens', 'sessions', 'password_reset_tokens', 'user_activation_tokens', 'support_access_entries', 'limit_refusals'] as $table) {
            $this->assertContains($table, $excluded);
        }
    }

    /**
     * @param  array<string, list<string>>  $schema
     *
     * @return list<string>
     */
    private function unclassifiedTables(ExportCatalog $catalog, array $schema): array
    {
        $known = [
            ...array_map(static fn ($section): string => $section->table(), $catalog->sections()),
            ...array_keys($catalog->excludedTables()),
            ...self::ENGINE_TABLES,
        ];

        return array_values(array_diff(array_keys($schema), $known));
    }

    /**
     * @param  array<string, list<string>>  $schema
     *
     * @return list<string>
     */
    private function unclassifiedColumns(ExportCatalog $catalog, array $schema): array
    {
        $missing = [];

        foreach ($catalog->sections() as $section) {
            foreach (array_diff($schema[$section->table()] ?? [], $section->columns(), array_keys($section->excludedColumns())) as $column) {
                $missing[] = $section->table() . '.' . $column;
            }
        }

        sort($missing);

        return $missing;
    }

    /**
     * The tables of the tenant's schema with their columns.
     *
     * @return array<string, list<string>>
     */
    private function schema(): array
    {
        $connection = DB::connection();
        $schema     = [];

        if ('pgsql' === $connection->getDriverName()) {
            $rows = $connection->select(
                "select c.relname as name from pg_class c join pg_namespace n on n.oid = c.relnamespace where n.nspname = current_schema() and c.relkind in ('r', 'p') and not c.relispartition order by c.relname",
            );

            foreach ($rows as $row) {
                $schema[$row->name] = array_map(
                    static fn (object $column): string => $column->column_name,
                    $connection->select('select column_name from information_schema.columns where table_schema = current_schema() and table_name = ? order by ordinal_position', [$row->name]),
                );
            }

            return $schema;
        }

        foreach ($connection->select("select name from sqlite_master where type = 'table' order by name") as $row) {
            $schema[$row->name] = array_map(
                static fn (object $column): string => $column->name,
                $connection->select('pragma table_info("' . $row->name . '")'),
            );
        }

        return $schema;
    }
}
