<?php

declare(strict_types=1);

namespace App\Infrastructure\DataExport\Jobs;

use App\Domains\Staff\Jobs\SendWorkspaceExportNoticeJob;
use App\Domains\Tenancy\Contracts\TenantInterface;
use App\Domains\Tenancy\Contracts\TenantRepositoryInterface;
use App\Domains\Tenancy\Services\TenantSwitcher;
use App\Infrastructure\DataExport\Enums\ExportFailure;
use App\Infrastructure\DataExport\Enums\ExportStatus;
use App\Infrastructure\DataExport\ExportStorage;
use App\Infrastructure\DataExport\WorkspaceExport;
use App\Infrastructure\DataExport\WorkspaceExports;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The hourly sweep over every active tenant (a stopped one included), switching to each for its own work:
 *  - a ready export past its expiry loses its archive, then its record;
 *  - a queued export not started within a day, or a build still running an hour after its lease, is marked failed
 *    (`stalled`), its archive, if any, deleted and whoever asked told;
 *  - a failed export's record is dropped once it is as old as an archive may be;
 *  - an archive under the tenant's export prefix that no ready record names, and is older than three hours, is deleted
 *    (an archive uploaded by a build that died before it was marked ready).
 * The staging directories of exports that died on this worker, older than three hours, are removed too — this job runs
 * on the export queue, so on the worker whose disk holds them.
 *
 * Not gated by the tenant's access mode. One tenant failing does not stop the others.
 */
final class PruneWorkspaceExportsJob implements ShouldQueue
{
    use Dispatchable;
    use Queueable;

    /** Hours an unreferenced archive or staging directory is left alone: a build in flight may own it. */
    public const int ORPHAN_AGE_HOURS = 3;

    public int $tries = 1;

    public int $timeout = 600;

    public function __construct()
    {
        $this->onConnection(BuildWorkspaceExportJob::CONNECTION);
        $this->onQueue(BuildWorkspaceExportJob::QUEUE);
    }

    public function handle(TenantRepositoryInterface $tenants, TenantSwitcher $switcher): void
    {
        foreach ($tenants->findAllActive() as $tenant) {
            try {
                $switcher->runForTenant($tenant, fn () => $this->pruneTenant($tenant));
            } catch (Throwable $exception) {
                Log::warning('data_export.prune_failed', ['tenant_id' => $tenant->getId(), 'exception' => $exception::class]);
            }
        }

        $this->pruneStaging();
    }

    private function pruneTenant(TenantInterface $tenant): void
    {
        $storage = app(ExportStorage::class);
        $exports = app(WorkspaceExports::class);
        $now     = CarbonImmutable::now('UTC');

        foreach (WorkspaceExport::query()->where('status', ExportStatus::Ready->value)->where('expires_at', '<', $now)->get() as $export) {
            if (null !== $export->path) {
                $storage->delete($export->path);
            }

            $export->delete();
        }

        $stalled = WorkspaceExport::query()
            ->whereIn('status', [ExportStatus::Queued->value, ExportStatus::Building->value])
            ->where('deadline_at', '<', $now)
            ->get();

        foreach ($stalled as $export) {
            if ($exports->markFailed((string) $export->getKey(), ExportFailure::Stalled->value)) {
                $storage->delete(WorkspaceExport::objectKey($tenant->getId(), (string) $export->getKey()));
                $this->tellRequester($tenant, $export);
            }
        }

        WorkspaceExport::query()
            ->where('status', ExportStatus::Failed->value)
            ->where('finished_at', '<', $now->subDays((int) config('data_export.ttl_days', 7)))
            ->delete();

        $kept = WorkspaceExport::query()->where('status', ExportStatus::Ready->value)->pluck('path')->filter()->all();

        foreach ($storage->objectsOf($tenant->getId()) as $key => $writtenAt) {
            if (! in_array($key, $kept, true) && $writtenAt->lt($now->subHours(self::ORPHAN_AGE_HOURS))) {
                $storage->delete($key);
            }
        }
    }

    /**
     * Tells whoever asked that the export was given up on, as a failed build does. Best effort: a queue that refuses
     * the mail leaves the export failed all the same, and the page says so.
     */
    private function tellRequester(TenantInterface $tenant, WorkspaceExport $export): void
    {
        try {
            SendWorkspaceExportNoticeJob::dispatch(
                $tenant->getId(),
                SendWorkspaceExportNoticeJob::FAILED,
                $export->requested_by,
                $export->requested_by_email,
            );
        } catch (Throwable $exception) {
            Log::warning('data_export.notice_not_queued', ['tenant_id' => $tenant->getId(), 'export_id' => (string) $export->getKey(), 'exception' => $exception::class]);
        }
    }

    private function pruneStaging(): void
    {
        $root = mb_rtrim((string) config('data_export.tmp_path'), '/');

        if (! is_dir($root)) {
            return;
        }

        $cutoff = CarbonImmutable::now()->subHours(self::ORPHAN_AGE_HOURS)->getTimestamp();

        foreach (File::directories($root) as $directory) {
            if (filemtime($directory) < $cutoff) {
                File::deleteDirectory($directory);
            }
        }
    }
}
