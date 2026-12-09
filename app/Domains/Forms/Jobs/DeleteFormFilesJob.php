<?php

declare(strict_types=1);

namespace App\Domains\Forms\Jobs;

use App\Domains\Forms\Services\FormFileEraser;
use App\Domains\Tenancy\Contracts\TenantRepositoryInterface;
use App\Domains\Tenancy\Queue\RespectsTenantAccessMode;
use App\Domains\Tenancy\Queue\StoppedTenantAction;
use App\Domains\Tenancy\Queue\TenantAccessGatedJob;
use App\Domains\Tenancy\Services\TenantSwitcher;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Force-deletes the files that were uploaded for a form that has been deleted. The form's `form_uploads` rows went with
 * it (foreign key), so the ids of their media files are carried here by the deleting transaction
 * ({@see \App\Domains\Forms\Services\FormAuthoringService::delete()}) and the job runs after its commit.
 */
final class DeleteFormFilesJob implements ShouldQueue, TenantAccessGatedJob
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    /**
     * @param  list<string>  $mediaFileIds
     */
    public function __construct(
        public readonly string $tenantId,
        public readonly array $mediaFileIds,
    ) {
        $this->onQueue('messaging.system');
    }

    public function accessModeTenantId(): string
    {
        return $this->tenantId;
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [new RespectsTenantAccessMode(StoppedTenantAction::Postpone)];
    }

    public function handle(TenantRepositoryInterface $tenants, TenantSwitcher $switcher, FormFileEraser $files): void
    {
        $switcher->runForTenant($tenants->getById($this->tenantId), function () use ($files): void {
            $files->deleteByMediaIds($this->tenantId, $this->mediaFileIds);
        });
    }
}
