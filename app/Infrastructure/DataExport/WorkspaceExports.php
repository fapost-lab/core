<?php

declare(strict_types=1);

namespace App\Infrastructure\DataExport;

use App\Domains\Audit\Contracts\AuditTrailInterface;
use App\Domains\Audit\DTOs\AuditRecord;
use App\Domains\Audit\Enums\AuditAction;
use App\Domains\Tenancy\Contracts\TenantAdminDirectoryInterface;
use App\Domains\Tenancy\Contracts\TenantInterface;
use App\Infrastructure\DataExport\Enums\ExportStatus;
use App\Infrastructure\DataExport\Exceptions\ExportNotDownloadableException;
use App\Infrastructure\DataExport\Jobs\BuildWorkspaceExportJob;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * The export of the workspace's data as an administrator meets it: asking for one, seeing it, downloading it, deleting
 * the file. The record is the tenant's own table (`workspace_exports`); the archive is an object on the installation's
 * disk ({@see ExportStorage}).
 *
 * Who may: an administrator of the tenant, as the staff domain answers ({@see TenantAdminDirectoryInterface}), the
 * platform support user never. Asked here and not through a Gate ability, because the gate's `before` lets every
 * administrator through and the support user holds the administrator role.
 *
 * One export is active per tenant (queued, building or ready): asking again returns it, and two clicks at once end in
 * the table's partial unique index, whose loser gets the winner's. Asking and deleting the file work while the tenant is
 * stopped. The job's own bookkeeping (lease, ready, failed) is here too, as conditional updates, so a status never
 * moves backwards.
 */
final readonly class WorkspaceExports
{
    /**
     * Hours a queued export may wait for its build to start before it counts as stalled. Generous on purpose: the
     * `exports` supervisor builds one export at a time, so many requests at once (tenants stopped together) queue
     * behind each other for hours; only a build whose job was lost should end here.
     */
    public const int QUEUED_DEADLINE_HOURS = 24;

    /**
     * Minutes a build may run, from its lease, before it counts as stalled: above the job's timeout, so only a worker
     * that died without reporting ends here.
     */
    public const int BUILDING_DEADLINE_MINUTES = 60;

    /** Minutes a worker holds the build before another could take it over. */
    private const int LEASE_MINUTES = 30;

    public function __construct(
        private TenantAdminDirectoryInterface $admins,
        private AuditTrailInterface $audit,
        private ExportStorage $storage,
    ) {
    }

    public function mayManage(string $userId): bool
    {
        return null !== $this->admins->find($userId);
    }

    /**
     * The latest export of the tenant, whatever its state; null when it never asked.
     */
    public function current(): ?WorkspaceExport
    {
        return WorkspaceExport::query()->orderByDesc('requested_at')->orderByDesc('id')->first();
    }

    public function find(string $id): ?WorkspaceExport
    {
        return WorkspaceExport::query()->find($id);
    }

    /**
     * The tenant's active export: queued, building or ready.
     */
    public function active(): ?WorkspaceExport
    {
        return WorkspaceExport::query()->whereIn('status', ExportStatus::active())->first();
    }

    /**
     * Records the request and queues the build once the record is committed; when an export is already active,
     * returns that one and starts nothing. The caller has checked {@see self::mayManage()}.
     *
     * @throws AuthorizationException when the person is not an administrator
     */
    public function request(string $userId, TenantInterface $tenant): WorkspaceExport
    {
        $by = $this->admins->find($userId) ?? throw new AuthorizationException();

        $active = $this->active();

        if ($active instanceof WorkspaceExport && $this->hasExpired($active)) {
            // The hourly sweep has not reached it yet: an expired archive must not keep a new export out.
            $this->removeExpired($active);
            $active = null;
        }

        if (null !== $active) {
            return $active;
        }

        $now = CarbonImmutable::now('UTC');

        try {
            return WorkspaceExport::query()->getConnection()->transaction(function () use ($by, $tenant, $now): WorkspaceExport {
                // An earlier failure is history once the admin asks again: the page shows the latest export only.
                WorkspaceExport::query()->where('status', ExportStatus::Failed->value)->delete();

                $export = WorkspaceExport::query()->create([
                    'tenant_id'          => $tenant->getId(),
                    'requested_by'       => $by->id,
                    'requested_by_email' => $by->email,
                    'status'             => ExportStatus::Queued,
                    'requested_at'       => $now,
                    'deadline_at'        => $now->addHours(self::QUEUED_DEADLINE_HOURS),
                    'attempts'           => 0,
                ]);

                $this->audit->record(new AuditRecord(
                    action: AuditAction::DataExportRequested,
                    subjectLabel: (string) $export->getKey(),
                ));

                BuildWorkspaceExportJob::dispatch($tenant->getId(), (string) $export->getKey())->afterCommit();

                return $export;
            });
        } catch (UniqueConstraintViolationException $violation) {
            return $this->active() ?? throw $violation;
        }
    }

    /**
     * Takes the build: queued to building, once. False when the export is gone or another worker has it.
     */
    public function lease(string $exportId): bool
    {
        $now = CarbonImmutable::now('UTC');

        return 1 === WorkspaceExport::query()
            ->whereKey($exportId)
            ->where('status', ExportStatus::Queued->value)
            ->update([
                'status'      => ExportStatus::Building->value,
                'started_at'  => $now,
                'lease_until' => $now->addMinutes(self::LEASE_MINUTES),
                'deadline_at' => $now->addMinutes(self::BUILDING_DEADLINE_MINUTES),
                'attempts'    => DB::raw('attempts + 1'),
                'updated_at'  => $now,
            ]);
    }

    /**
     * Building to ready, once, with the archive's key, size and what it counted. False when the export is no longer
     * building (given up on meanwhile, or deleted).
     *
     * @param  array<string, mixed>  $counts
     */
    public function markReady(string $exportId, string $key, int $bytes, array $counts): bool
    {
        $now = CarbonImmutable::now('UTC');

        return 1 === WorkspaceExport::query()
            ->whereKey($exportId)
            ->where('status', ExportStatus::Building->value)
            ->update([
                'status'      => ExportStatus::Ready->value,
                'path'        => $key,
                'size_bytes'  => $bytes,
                'counts'      => json_encode($counts, JSON_THROW_ON_ERROR),
                'finished_at' => $now,
                'expires_at'  => $now->addDays((int) config('data_export.ttl_days', 7)),
                'lease_until' => null,
                'updated_at'  => $now,
            ]);
    }

    /**
     * Queued or building to failed, with a class name or a code and never a message. False when it already ended.
     */
    public function markFailed(string $exportId, string $failure): bool
    {
        $now = CarbonImmutable::now('UTC');

        return 1 === WorkspaceExport::query()
            ->whereKey($exportId)
            ->whereIn('status', [ExportStatus::Queued->value, ExportStatus::Building->value])
            ->update([
                'status'      => ExportStatus::Failed->value,
                'failure'     => mb_substr($failure, 0, 255),
                'finished_at' => $now,
                'path'        => null,
                'lease_until' => null,
                'updated_at'  => $now,
            ]);
    }

    /**
     * Deletes the archive and the record of a ready or failed export, on an administrator's word. False for one that
     * is still being built, which is left alone.
     */
    public function discard(WorkspaceExport $export): bool
    {
        if (! in_array($export->status, [ExportStatus::Ready, ExportStatus::Failed], true)) {
            return false;
        }

        if (null !== $export->path) {
            $this->storage->delete($export->path);
        }

        $export->getConnection()->transaction(function () use ($export): void {
            $export->delete();
            // Nothing is left to show after the file went: an older failure would come back as the latest export.
            WorkspaceExport::query()->where('status', ExportStatus::Failed->value)->delete();

            $this->audit->record(new AuditRecord(
                action: AuditAction::DataExportDeleted,
                subjectLabel: (string) $export->getKey(),
            ));
        });

        return true;
    }

    /**
     * Opens the archive for a download and records that it was taken.
     *
     * @return resource
     *
     * @throws ExportNotDownloadableException when it is not ready, has expired or its file is gone
     */
    public function openDownload(WorkspaceExport $export)
    {
        if (! $export->isDownloadable() || null === $export->path) {
            throw new ExportNotDownloadableException();
        }

        $stream = $this->storage->stream($export->path) ?? throw new ExportNotDownloadableException();

        $this->audit->record(new AuditRecord(
            action: AuditAction::DataExportDownloaded,
            subjectLabel: (string) $export->getKey(),
        ));

        return $stream;
    }

    private function hasExpired(WorkspaceExport $export): bool
    {
        return ExportStatus::Ready === $export->status && null !== $export->expires_at && $export->expires_at->isPast();
    }

    private function removeExpired(WorkspaceExport $export): void
    {
        if (null !== $export->path) {
            $this->storage->delete($export->path);
        }

        $export->delete();
    }
}
