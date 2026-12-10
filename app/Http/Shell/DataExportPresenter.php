<?php

declare(strict_types=1);

namespace App\Http\Shell;

use App\Infrastructure\DataExport\Enums\ExportFailure;
use App\Infrastructure\DataExport\Enums\ExportStatus;
use App\Infrastructure\DataExport\WorkspaceExport;
use App\Infrastructure\DataExport\WorkspaceExports;

/**
 * What the export page shows: the tenant's latest export in the words the page needs, and the addresses it acts on.
 * Times are ISO 8601 UTC strings the page writes out and labels as UTC. A failure is shown as the one cause a person
 * can act on (`size_limit`) or as a generic failure; the exception's class is never sent.
 */
final readonly class DataExportPresenter
{
    public function __construct(private WorkspaceExports $exports)
    {
    }

    /**
     * @return array{current: array<string, mixed>|null, ttlDays: int, urls: array{index: string, status: string, request: string}}
     */
    public function page(): array
    {
        return [
            'current' => $this->state(),
            'ttlDays' => (int) config('data_export.ttl_days', 7),
            'urls'    => [
                'index'   => route('console.admin.data-export.index', [], false),
                'status'  => route('console.admin.data-export.status', [], false),
                'request' => route('console.admin.data-export.store', [], false),
            ],
        ];
    }

    /**
     * The latest export, or null when there never was one.
     *
     * @return array{id: string, status: string, requestedAt: string, requestedBy: string, expiresAt: string|null, sizeBytes: int|null, failure: string|null, downloadUrl: string|null, deleteUrl: string|null}|null
     */
    public function state(): ?array
    {
        $export = $this->exports->current();

        if (! $export instanceof WorkspaceExport) {
            return null;
        }

        $id = (string) $export->getKey();

        return [
            'id'          => $id,
            'status'      => $export->status->value,
            'requestedAt' => $export->requested_at->toIso8601ZuluString(),
            'requestedBy' => $export->requested_by_email,
            'expiresAt'   => $export->expires_at?->toIso8601ZuluString(),
            'sizeBytes'   => $export->size_bytes,
            'failure'     => ExportStatus::Failed === $export->status
                ? (ExportFailure::SizeLimit->value === $export->failure ? ExportFailure::SizeLimit->value : 'failed')
                : null,
            'downloadUrl' => $export->isDownloadable() ? route('console.admin.data-export.download', ['export' => $id], false) : null,
            'deleteUrl'   => in_array($export->status, [ExportStatus::Ready, ExportStatus::Failed], true)
                ? route('console.admin.data-export.destroy', ['export' => $id], false)
                : null,
        ];
    }

    /**
     * Whether a downloadable export exists: the deletion screens remind the admin to export first when it does not.
     */
    public function hasReadyExport(): bool
    {
        return $this->exports->current()?->isDownloadable() ?? false;
    }
}
