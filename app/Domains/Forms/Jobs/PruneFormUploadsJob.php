<?php

declare(strict_types=1);

namespace App\Domains\Forms\Jobs;

use App\Domains\Forms\Models\FormUpload;
use App\Domains\Forms\Repositories\FormUploadRepository;
use App\Domains\Forms\Services\FormFileEraser;
use App\Domains\Tenancy\Contracts\TenantRepositoryInterface;
use App\Domains\Tenancy\Services\TenantSwitcher;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Removes what an abandoned form page left behind: a file uploaded for a file field whose submission never claimed it,
 * once the link it was uploaded under (and the hour the use-marks are kept for) is over. The row goes first, only while
 * it is still unclaimed, so a claim that lands meanwhile keeps its file; then the media file is force-deleted, which
 * takes the stored object too when no other file shares it.
 *
 * Runs hourly over every active tenant, switching to each one for its own work (`conventions/worker-safety.md`); a
 * file whose row was removed but whose delete failed is found by the erasure sweep's form-file phase.
 */
final class PruneFormUploadsJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    private const int CHUNK = 200;

    public function __construct()
    {
        $this->onQueue('messaging.system');
    }

    public function handle(
        TenantRepositoryInterface $tenants,
        TenantSwitcher $switcher,
        FormUploadRepository $uploads,
        FormFileEraser $files,
    ): void {
        foreach ($tenants->findAllActive() as $tenant) {
            $switcher->runForTenant($tenant, function () use ($uploads, $files, $tenant): void {
                $now = CarbonImmutable::now();

                do {
                    $abandoned = $uploads->abandoned($now, self::CHUNK);
                    $removed   = 0;

                    foreach ($abandoned as $upload) {
                        if ($this->prune($upload, $uploads, $files, (string) $tenant->getId())) {
                            ++$removed;
                        }
                    }
                    // A chunk in which nothing could be removed (a row claimed meanwhile) ends the pass: it would be read again.
                } while ($removed > 0 && self::CHUNK === $abandoned->count());
            });
        }
    }

    private function prune(FormUpload $upload, FormUploadRepository $uploads, FormFileEraser $files, string $tenantId): bool
    {
        if (1 !== $uploads->deleteUnclaimed([(string) $upload->getKey()])) {
            return false;
        }

        $files->deleteByMediaIds($tenantId, [(string) $upload->media_file_id]);

        return true;
    }
}
