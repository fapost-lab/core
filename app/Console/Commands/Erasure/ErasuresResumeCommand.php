<?php

declare(strict_types=1);

namespace App\Console\Commands\Erasure;

use App\Domains\Tenancy\Contracts\TenantInterface;
use App\Domains\Tenancy\Contracts\TenantRepositoryInterface;
use App\Domains\Tenancy\Services\TenantSwitcher;
use App\Infrastructure\Erasure\DataErasure;
use App\Infrastructure\Erasure\Enums\ErasureStatus;
use App\Infrastructure\Erasure\ErasureTuning;
use App\Infrastructure\Erasure\Jobs\EraseOwnerDataJob;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Queues again the erasures of deleted owners that stopped moving: unfinished ones idle for a quarter of an hour (a
 * worker died, a deploy cut the job off, the queue lost it) and failed ones that have not used up their attempts. The
 * job's uniqueness and the erasure's lease keep a second job from leading an erasure that is in fact still running.
 *
 * An erasure that failed too often is left `failed` and reported once a day as `erasure.gave_up`; `--id` queues one
 * regardless, for an operator who has fixed the cause.
 */
final class ErasuresResumeCommand extends Command
{
    /** @var string */
    protected $signature = 'erasures:resume {--tenant= : Slug of one tenant; every active tenant when omitted} {--id= : Queue this erasure whatever its state}';

    /** @var string */
    protected $description = 'Queues again the erasures of deleted owners that stopped moving';

    public function __construct(
        private readonly TenantRepositoryInterface $tenants,
        private readonly TenantSwitcher $tenantSwitcher,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $slug = $this->option('tenant');
        $id   = $this->option('id');

        if (null !== $id && (! is_string($id) || '' === $id)) {
            $this->error('The --id option needs an erasure id.');

            return self::FAILURE;
        }

        $targets = $this->targets(is_string($slug) && '' !== $slug ? $slug : null);

        if (null === $targets) {
            $this->error('No such tenant.');

            return self::FAILURE;
        }

        $queued = 0;
        $failed = 0;

        foreach ($targets as $tenant) {
            try {
                $count = $this->tenantSwitcher->runForTenant($tenant, fn (): int => $this->resume($tenant, is_string($id) ? $id : null));
                $queued += $count;

                $this->line("✔ {$tenant->getSlug()}: queued {$count}");
            } catch (Throwable $throwable) {
                $this->line("✘ {$tenant->getSlug()}: " . $throwable::class);
                ++$failed;
            }
        }

        $this->info("Erasures queued: {$queued}");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @return list<TenantInterface>|null null when the named tenant does not exist
     */
    private function targets(?string $slug): ?array
    {
        if (null === $slug) {
            return array_values($this->tenants->findAllActive());
        }

        $tenant = $this->tenants->findBySlug($slug);

        return null === $tenant ? null : [$tenant];
    }

    private function resume(TenantInterface $tenant, ?string $id): int
    {
        $tuning = ErasureTuning::fromConfig();

        if (null !== $id) {
            $erasure = DataErasure::query()->find($id);

            if (null === $erasure || ErasureStatus::Done === $erasure->status) {
                return 0;
            }

            EraseOwnerDataJob::dispatch($tenant->getId(), (string) $erasure->getKey());

            return 1;
        }

        $idleSince = CarbonImmutable::now()->subMinutes($tuning->resumeIdleMinutes);
        $queued    = 0;

        $candidates = DataErasure::query()
            ->where(function ($query) use ($idleSince, $tuning): void {
                $query
                    ->where(fn ($idle) => $idle
                        ->whereIn('status', array_map(static fn (ErasureStatus $status): string => $status->value, ErasureStatus::unfinished()))
                        ->where('updated_at', '<', $idleSince))
                    ->orWhere(fn ($failed) => $failed
                        ->where('status', ErasureStatus::Failed->value)
                        ->where('attempts', '<', $tuning->maxAttempts));
            })
            ->orderBy('created_at')
            ->get();

        foreach ($candidates as $erasure) {
            EraseOwnerDataJob::dispatch($tenant->getId(), (string) $erasure->getKey());
            ++$queued;
        }

        $this->reportGivenUp($tenant, $tuning->maxAttempts);

        return $queued;
    }

    private function reportGivenUp(TenantInterface $tenant, int $maxAttempts): void
    {
        $gaveUp = DataErasure::query()
            ->where('status', ErasureStatus::Failed->value)
            ->where('attempts', '>=', $maxAttempts)
            ->get();

        foreach ($gaveUp as $erasure) {
            // Once a day an erasure stays given up, not every quarter of an hour.
            if (! Cache::add("erasure:gave_up:{$erasure->getKey()}", true, 86400)) {
                continue;
            }

            Log::error('erasure.gave_up', [
                'tenant_id'  => $tenant->getId(),
                'erasure_id' => $erasure->getKey(),
                'owner_type' => $erasure->owner_type->value,
                'step'       => $erasure->step,
            ]);
        }
    }
}
