<?php

declare(strict_types=1);

namespace App\Infrastructure\DataExport\Jobs;

use App\Domains\Staff\Jobs\SendWorkspaceExportNoticeJob;
use App\Domains\Tenancy\Contracts\TenantInterface;
use App\Domains\Tenancy\Contracts\TenantRepositoryInterface;
use App\Domains\Tenancy\Services\TenantSwitcher;
use App\Infrastructure\DataExport\Enums\ExportFailure;
use App\Infrastructure\DataExport\Exceptions\ExportTooLargeException;
use App\Infrastructure\DataExport\ExportArchiveBuilder;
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
 * Builds one workspace's export in a single pass, on one worker: the archive grows in that worker's own staging
 * directory, so the build cannot move to another worker half way. It reads in batches by key inside the tenant's switch
 * and takes no long transaction (the export is not a snapshot).
 *
 * The order carries the correctness against a deletion of the tenant, which does not wait for an export
 * ({@see \App\Domains\Tenancy\Services\TenantDecommissioner}: stop serving, then purge `tenants/{id}/`, then drop the
 * schema): build, upload the archive, and only then read the tenant's row again from the landlord. A tenant that is no
 * longer served by then has its just-uploaded archive deleted by this job and nothing more is written; one that is
 * served is marked ready, and a purge that follows removes the archive itself. A tenant that no longer exists ends the
 * job quietly.
 *
 * Not gated by the tenant's access mode: a stopped tenant may export its data. On its own queue and connection, whose
 * `retry_after` is above the timeout, and never retried: a build that died half way is a failed export the
 * administrator asks for again. A workspace over the size ceiling ends `failed` with the code `size_limit`; any other
 * failure records only the exception's class, because a message may quote a value.
 */
final class BuildWorkspaceExportJob implements ShouldQueue
{
    use Dispatchable;
    use Queueable;

    public const string CONNECTION = 'redis-long';

    public const string QUEUE = 'data.export';

    /** Seconds one build may take; the connection's `retry_after` is larger. */
    public const int TIMEOUT_SECONDS = 1500;

    public int $tries = 1;

    public int $timeout = self::TIMEOUT_SECONDS;

    public bool $failOnTimeout = true;

    public function __construct(
        public readonly string $tenantId,
        public readonly string $exportId,
    ) {
        $this->onConnection(self::CONNECTION);
        $this->onQueue(self::QUEUE);
    }

    public function handle(TenantRepositoryInterface $tenants, TenantSwitcher $switcher): void
    {
        $tenant = $tenants->findById($this->tenantId);

        if (null === $tenant) {
            Log::info('data_export.tenant_gone', ['tenant_id' => $this->tenantId, 'export_id' => $this->exportId]);

            return;
        }

        if (! $tenant->isActive()) {
            Log::info('data_export.tenant_not_served', ['tenant_id' => $this->tenantId, 'export_id' => $this->exportId]);

            return;
        }

        $switcher->runForTenant($tenant, fn () => $this->build($tenant, $tenants));
    }

    public function failed(Throwable $exception): void
    {
        try {
            File::deleteDirectory(ExportArchiveBuilder::workingDirectory($this->exportId));
        } catch (Throwable) {
            // The hourly prune finds a stale staging directory by its age.
        }

        // The archive goes only when this failure is what ended the export: one already marked ready (the job failed
        // after that, on a timeout or a redelivery) keeps its archive, or the page would offer a file that is gone.
        if ($this->recordFailure($exception::class)) {
            try {
                app(ExportStorage::class)->delete(WorkspaceExport::objectKey($this->tenantId, $this->exportId));
            } catch (Throwable) {
                // The hourly prune deletes an archive no ready export owns.
            }
        }
    }

    private function build(TenantInterface $tenant, TenantRepositoryInterface $tenants): void
    {
        $exports = app(WorkspaceExports::class);

        if (! $exports->lease($this->exportId)) {
            return;
        }

        try {
            $archive = app(ExportArchiveBuilder::class)->build($tenant, $this->exportId, CarbonImmutable::now('UTC'));
            $storage = app(ExportStorage::class);
            $key     = $storage->put($this->tenantId, $this->exportId, $archive->zipPath);

            $served = $tenants->findById($this->tenantId);

            if (null === $served || ! $served->isActive()) {
                $storage->delete($key);

                Log::info('data_export.tenant_removed_meanwhile', ['tenant_id' => $this->tenantId, 'export_id' => $this->exportId]);

                return;
            }

            if (! $exports->markReady($this->exportId, $key, $archive->bytes, $archive->counts)) {
                $storage->delete($key);

                return;
            }

            $this->notify(SendWorkspaceExportNoticeJob::READY);
        } catch (ExportTooLargeException) {
            $exports->markFailed($this->exportId, ExportFailure::SizeLimit->value);

            $this->notify(SendWorkspaceExportNoticeJob::FAILED, tooLarge: true);
        } finally {
            File::deleteDirectory(ExportArchiveBuilder::workingDirectory($this->exportId));
        }
    }

    /**
     * Marks the export failed and tells who asked, when the tenant is still served. Runs from the queue's failure
     * path, outside any tenant switch, and never throws: nothing more can be recorded for a schema that is gone.
     *
     * @return bool true when this failure ended the export, or nothing of it can be kept: the tenant or its schema is
     *              gone; false when the export had already ended (ready, failed, deleted)
     */
    private function recordFailure(string $failure): bool
    {
        try {
            $tenants = app(TenantRepositoryInterface::class);
            $tenant  = $tenants->findById($this->tenantId);

            if (null === $tenant) {
                return true;
            }

            return (bool) app(TenantSwitcher::class)->runForTenant($tenant, function () use ($failure, $tenant): bool {
                if (! app(WorkspaceExports::class)->markFailed($this->exportId, $failure)) {
                    return false;
                }

                if ($tenant->isActive()) {
                    $this->notify(SendWorkspaceExportNoticeJob::FAILED);
                }

                return true;
            });
        } catch (Throwable) {
            // The schema may be gone already; the export's record goes with it.
            return true;
        }
    }

    /**
     * Queues the mail. Best effort: by now the export is ready or failed on its own, and a queue that refuses the mail
     * must not turn a finished export into a failure (whose cleanup would delete a ready archive).
     */
    private function notify(string $kind, bool $tooLarge = false): void
    {
        try {
            $export = app(WorkspaceExports::class)->find($this->exportId);

            if (! $export instanceof WorkspaceExport) {
                return;
            }

            SendWorkspaceExportNoticeJob::dispatch(
                $this->tenantId,
                $kind,
                $export->requested_by,
                $export->requested_by_email,
                $export->expires_at?->toIso8601ZuluString(),
                $tooLarge,
            );
        } catch (Throwable $exception) {
            Log::warning('data_export.notice_not_queued', ['tenant_id' => $this->tenantId, 'export_id' => $this->exportId, 'exception' => $exception::class]);
        }
    }
}
