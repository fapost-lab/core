<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Workspace data export
|--------------------------------------------------------------------------
|
| How the export of a workspace's data is built, kept and bounded (App\Infrastructure\DataExport). These are
| deployment values, not tenant settings: they describe the worker's disk and the installation's storage.
|
| ttl_days    — how long a finished archive stays downloadable before the hourly `exports:prune` deletes it.
| max_bytes   — the ceiling of one archive (data plus media). An export over it fails with the code `size_limit`;
|               raise it only together with the free disk of the worker that runs the `exports` supervisor, which
|               needs about twice the archive's size in `tmp_path`.
| tmp_path    — where one export is staged while it is built. Local to the worker, outside storage/app/tenants.
| chunk       — rows read per batch while an entity is written.
| free_margin_bytes — free disk left over beyond twice the estimate before an export may start.
*/
return [
    'ttl_days'          => 7,
    'max_bytes'         => (int) env('DATA_EXPORT_MAX_BYTES', 5 * 1024 * 1024 * 1024),
    'tmp_path'          => env('DATA_EXPORT_TMP_PATH', storage_path('app/export-tmp')),
    'chunk'             => 1000,
    'free_margin_bytes' => 256 * 1024 * 1024,
];
