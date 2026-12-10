<?php

declare(strict_types=1);

namespace App\Domains\Tenancy\Services;

use App\Domains\Tenancy\Contracts\TenantRepositoryInterface;
use App\Domains\Tenancy\Support\TenantHost;
use Fapost\Foundation\Tenancy\Contracts\TenantDataExportInterface;
use Illuminate\Support\Str;

/**
 * Where a tenant's administrators ask for and download an export of the workspace's data: the page `/admin/data-export`
 * on the tenant's own host (in `single` mode, on the installation's one address).
 *
 * Reads the tenant's row from the landlord, and nothing else: it switches no schema, starts nothing, and does not look
 * at whether an export exists, so an operator package may call it once per tenant in a mail run. Null for a tenant it
 * does not know (an id that is not a UUID included) and for one that is not active (a pending tenant has no workspace yet; an inactive one is being removed).
 * The URL is the page only, never the file: whoever opens it must be an administrator signed in on that host.
 */
final readonly class CoreTenantDataExport implements TenantDataExportInterface
{
    public const string PATH = '/admin/data-export';

    public function __construct(private TenantRepositoryInterface $tenants)
    {
    }

    public function pageUrl(string $tenantId): ?string
    {
        // Tenant ids are UUIDs: anything else is unknown, and never reaches the landlord's uuid column, where PostgreSQL
        // would refuse it (and abort a surrounding transaction) instead of finding nothing.
        $tenant = Str::isUuid($tenantId) ? $this->tenants->findById($tenantId) : null;

        if (null === $tenant || ! $tenant->isActive()) {
            return null;
        }

        return TenantHost::urlFor($tenant, self::PATH);
    }
}
