<?php

declare(strict_types=1);

namespace Tests\Feature\DataExport;

use App\Domains\Tenancy\Models\Tenant;
use App\Domains\Tenancy\Models\TenantStatus;
use App\Domains\Tenancy\Services\CoreTenantDataExport;
use Fapost\Foundation\Tenancy\Contracts\TenantDataExportInterface;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\RunsInHostMode;
use Tests\Feature\FeatureTestCase;

/**
 * The address Core gives an operator package for the export page: the tenant's own host, in `host` mode, the
 * installation's address in `single`, and nothing for a tenant that is unknown, still being set up or being removed.
 * It reads the landlord row and nothing else.
 */
final class CoreTenantDataExportTest extends FeatureTestCase
{
    use RunsInHostMode;

    private const string TENANT_ID = '00000000-0000-0000-0000-000000000001';

    protected function setUp(): void
    {
        parent::setUp();

        $this->provisionSecondTenant();
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        $this->restoreTenancyResolution();
    }

    public function test_the_container_resolves_the_contract_to_core(): void
    {
        $this->assertInstanceOf(CoreTenantDataExport::class, $this->app->make(TenantDataExportInterface::class));
    }

    public function test_it_gives_the_page_on_the_tenant_host_in_host_mode(): void
    {
        $slug = Tenant::on('landlord')->findOrFail(self::TENANT_ID)->slug;

        $url = $this->app->make(TenantDataExportInterface::class)->pageUrl(self::TENANT_ID);

        // The scheme and port come from APP_URL (CI runs with a port), the host from the tenant.
        $port = parse_url((string) config('app.url'), PHP_URL_PORT);
        $port = is_int($port) ? ':' . $port : '';

        $this->assertSame('http://' . $slug . '.' . config('tenancy.base_domain') . $port . '/admin/data-export', $url);
        $this->assertSame('http://second.' . config('tenancy.base_domain') . $port . '/admin/data-export', $this->app->make(TenantDataExportInterface::class)->pageUrl('00000000-0000-0000-0000-000000000002'));
    }

    public function test_it_is_null_for_a_tenant_that_is_unknown_pending_or_not_active(): void
    {
        $contract = $this->app->make(TenantDataExportInterface::class);

        $this->assertNull($contract->pageUrl('00000000-0000-0000-0000-0000000000ee'));

        foreach ([TenantStatus::Pending, TenantStatus::Inactive, TenantStatus::Suspended] as $status) {
            Tenant::on('landlord')->whereKey('00000000-0000-0000-0000-000000000002')->update(['status' => $status->value]);

            $this->assertNull($contract->pageUrl('00000000-0000-0000-0000-000000000002'), $status->value);
        }
    }

    public function test_an_id_that_is_not_a_uuid_is_unknown_without_a_query(): void
    {
        $queries = [];

        DB::listen(static function ($query) use (&$queries): void {
            $queries[] = $query->sql;
        });

        $this->assertNull($this->app->make(TenantDataExportInterface::class)->pageUrl('not-a-uuid'));
        $this->assertSame([], $queries, 'PostgreSQL refuses a non-UUID on the uuid column instead of finding nothing.');
    }

    public function test_it_asks_nothing_of_the_tenant_schema(): void
    {
        $queries = [];

        DB::listen(static function ($query) use (&$queries): void {
            $queries[] = [$query->connectionName, $query->sql];
        });

        $this->app->make(TenantDataExportInterface::class)->pageUrl(self::TENANT_ID);

        $this->assertNotEmpty($queries);
        $this->assertSame([], array_filter($queries, static fn (array $query): bool => 'landlord' !== $query[0] || str_contains($query[1], 'workspace_exports')));
    }
}
