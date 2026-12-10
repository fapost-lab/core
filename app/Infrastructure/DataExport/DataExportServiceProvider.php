<?php

declare(strict_types=1);

namespace App\Infrastructure\DataExport;

use Illuminate\Support\ServiceProvider;

/**
 * Wires the export of a workspace's data. The domains it reads (Conversation, Flow) depend on nothing here: the export
 * reaches their partitioned tables through their own ports, and everything else through the catalog's allow-list.
 */
final class DataExportServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Bound, not shared: these resolve the audit trail, which is scoped, and the connection of the current tenant.
        $this->app->bind(WorkspaceExports::class);
        $this->app->bind(ExportCatalog::class);
        $this->app->bind(ExportArchiveBuilder::class);
        $this->app->bind(ExportStorage::class);
    }
}
