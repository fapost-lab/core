<?php

declare(strict_types=1);

namespace App\Infrastructure\Erasure\Jobs;

use App\Domains\Tenancy\Contracts\TenantRepositoryInterface;
use App\Domains\Tenancy\Queue\RespectsTenantAccessMode;
use App\Domains\Tenancy\Queue\StoppedTenantAction;
use App\Domains\Tenancy\Queue\TenantAccessGatedJob;
use App\Domains\Tenancy\Services\TenantSwitcher;
use App\Infrastructure\Erasure\DataErasure;
use App\Infrastructure\Erasure\Enums\ErasureStatus;
use App\Infrastructure\Erasure\ErasureRunner;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Runs one segment of a deleted owner's erasure inside the tenant and queues the next, until the erasure is done.
 *
 * Unique until it starts: at most one job per erasure waits in the queue, and the running one may queue its own
 * continuation. The erasure's lease keeps two workers from leading it even so ({@see ErasureRunner}). A stopped tenant
 * postpones the job (an erasure is owed, not dropped); a tenant that no longer exists ends it quietly. A job that
 * gives up marks the erasure `failed` with the exception's class only — a message may quote a value — and
 * `erasures:resume` picks it up again.
 *
 * On the sync connection a delayed dispatch runs at once, so the closing pass does not wait for `settle_after` there:
 * waiting would queue the same job again until the memory ran out.
 */
final class EraseOwnerDataJob implements ShouldBeUniqueUntilProcessing, ShouldQueue, TenantAccessGatedJob
{
    use Dispatchable;
    use Queueable;

    public const string QUEUE = 'data.erasure';

    public int $timeout = 60;

    public int $tries = 3;

    /** Seconds the uniqueness lock outlives a queued copy that was lost; above the postponement of a stopped tenant. */
    public int $uniqueFor = 7200;

    public function __construct(
        public readonly string $tenantId,
        public readonly string $erasureId,
    ) {
        $this->onQueue(self::QUEUE);
    }

    public function uniqueId(): string
    {
        return $this->erasureId;
    }

    public function accessModeTenantId(): string
    {
        return $this->tenantId;
    }

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [30, 120];
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [new RespectsTenantAccessMode(StoppedTenantAction::Postpone)];
    }

    public function handle(TenantRepositoryInterface $tenants, TenantSwitcher $switcher): void
    {
        $tenant = $tenants->findById($this->tenantId);

        if (null === $tenant) {
            Log::info('erasure.tenant_gone', ['tenant_id' => $this->tenantId, 'erasure_id' => $this->erasureId]);

            return;
        }

        $outcome = $switcher->runForTenant(
            $tenant,
            fn () => app(ErasureRunner::class)->runSegment($this->erasureId, ! $this->job instanceof SyncJob),
        );

        if ($outcome->continues) {
            self::dispatch($this->tenantId, $this->erasureId)->delay($outcome->delaySeconds > 0 ? $outcome->delaySeconds : null);
        }
    }

    public function failed(Throwable $exception): void
    {
        try {
            $tenant = app(TenantRepositoryInterface::class)->findById($this->tenantId);

            if (null === $tenant) {
                return;
            }

            app(TenantSwitcher::class)->runForTenant($tenant, function () use ($exception): void {
                $erasure = DataErasure::query()->find($this->erasureId);

                if (null === $erasure || ErasureStatus::Done === $erasure->status) {
                    return;
                }

                $erasure->forceFill([
                    'status'     => ErasureStatus::Failed,
                    'attempts'   => $erasure->attempts + 1,
                    'last_error' => $exception::class,
                ])->save();

                Log::error('erasure.failed', [
                    'tenant_id'  => $this->tenantId,
                    'erasure_id' => $this->erasureId,
                    'owner_type' => $erasure->owner_type->value,
                    'step'       => $erasure->step,
                    'exception'  => $exception::class,
                ]);
            });
        } catch (Throwable) {
            // Nothing more can be recorded; `erasures:resume` finds the erasure by its age.
        }
    }
}
