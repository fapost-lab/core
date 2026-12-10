<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domains\Tenancy\Contracts\TenantContextInterface;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\DataExportRequest;
use App\Http\Shell\DataExportPresenter;
use App\Infrastructure\DataExport\Exceptions\ExportNotDownloadableException;
use App\Infrastructure\DataExport\WorkspaceExport;
use App\Infrastructure\DataExport\WorkspaceExports;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * An administrator exporting the workspace's data: asking for an export, watching it, downloading the archive and
 * deleting its file. Authorization is the request's ({@see DataExportRequest}); the service records, audits and queues.
 *
 * Asking and deleting the file are open to a stopped workspace too (its admins may take their data out), and are the
 * only writes there besides the deletion request.
 */
final class DataExportController extends Controller
{
    public function index(DataExportRequest $request, DataExportPresenter $presenter): Response
    {
        return Inertia::render('Console/DataExport/Index', $presenter->page());
    }

    public function status(DataExportRequest $request, DataExportPresenter $presenter): JsonResponse
    {
        return response()->json(['export' => $presenter->state()]);
    }

    public function store(DataExportRequest $request, WorkspaceExports $exports, TenantContextInterface $context): RedirectResponse
    {
        $export = $exports->request((string) $request->user()?->getKey(), $context->get());

        if ($export->wasRecentlyCreated) {
            Inertia::flash('success', trans('console.data_export.requested'));
        } else {
            Inertia::flash('success', trans('console.data_export.already_active'));
        }

        return redirect(route('console.admin.data-export.index', [], false));
    }

    public function download(DataExportRequest $request, string $export, WorkspaceExports $exports, TenantContextInterface $context): StreamedResponse
    {
        $record = $this->find($exports, $export);

        try {
            $stream = $exports->openDownload($record);
        } catch (ExportNotDownloadableException) {
            abort(404);
        }

        $name = sprintf('%s-export-%s.zip', $context->get()->getSlug(), ($record->finished_at ?? $record->requested_at)->utc()->format('Y-m-d'));

        return response()->streamDownload(
            static function () use ($stream): void {
                fpassthru($stream);
                fclose($stream);
            },
            $name,
            [
                'Content-Type'           => 'application/zip',
                'Content-Length'         => (string) $record->size_bytes,
                'Cache-Control'          => 'no-store, private',
                'X-Content-Type-Options' => 'nosniff',
            ],
        );
    }

    public function destroy(DataExportRequest $request, string $export, WorkspaceExports $exports): RedirectResponse
    {
        if ($exports->discard($this->find($exports, $export))) {
            Inertia::flash('success', trans('console.data_export.deleted'));
        } else {
            Inertia::flash('error', trans('console.data_export.still_building'));
        }

        return redirect(route('console.admin.data-export.index', [], false));
    }

    private function find(WorkspaceExports $exports, string $id): WorkspaceExport
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }

        return $exports->find($id) ?? abort(404);
    }
}
