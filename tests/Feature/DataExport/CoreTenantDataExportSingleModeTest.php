<?php

declare(strict_types=1);

namespace Tests\Feature\DataExport;

use Fapost\Foundation\Tenancy\Contracts\TenantDataExportInterface;
use Tests\Feature\FeatureTestCase;

/**
 * In `single` mode the one tenant has no host of its own: the export page is at the installation's address.
 */
final class CoreTenantDataExportSingleModeTest extends FeatureTestCase
{
    public function test_it_gives_the_installation_s_own_address(): void
    {
        $this->assertSame('single', config('tenancy.resolution'));

        $this->assertSame(
            url('/admin/data-export'),
            $this->app->make(TenantDataExportInterface::class)->pageUrl('00000000-0000-0000-0000-000000000001'),
        );
    }

    public function test_it_is_still_null_for_an_unknown_tenant(): void
    {
        $this->assertNull($this->app->make(TenantDataExportInterface::class)->pageUrl('00000000-0000-0000-0000-0000000000ee'));
    }
}
