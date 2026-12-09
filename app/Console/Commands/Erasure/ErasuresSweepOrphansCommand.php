<?php

declare(strict_types=1);

namespace App\Console\Commands\Erasure;

use App\Domains\Tenancy\Contracts\TenantInterface;
use App\Domains\Tenancy\Contracts\TenantRepositoryInterface;
use App\Domains\Tenancy\Services\TenantSwitcher;
use App\Infrastructure\Erasure\Enums\ErasureStatus;
use App\Infrastructure\Erasure\OrphanSweep;
use Illuminate\Console\Command;
use Throwable;

/**
 * Finds the data that deleting a contact, an assistant or a channel left behind before its erasure existed — messages
 * of threads that are gone, operator notifications about them, sessions of deleted assistants, and the flows,
 * triggers and content groups of deleted assistants — and, with `--execute`, erases it in the background.
 *
 * By default it only counts, per tenant, and writes nothing. `--execute` records one `orphans` erasure per tenant
 * (or returns the one already under way), first taking the flows of deleted assistants out of service, and queues its
 * job on `data.erasure`; the command returns at once and the progress is `erasures:status`. Erasing cannot be undone:
 * only a backup of the database and the file storage brings the data back. Every active tenant is swept; a stopped
 * tenant only when named with `--tenant`.
 */
final class ErasuresSweepOrphansCommand extends Command
{
    /** @var string */
    protected $signature = 'erasures:sweep-orphans {--tenant= : Slug of one tenant (a stopped one too); every active tenant when omitted} {--execute : Erase what is found; without it nothing is written}';

    /** @var string */
    protected $description = 'Counts, and with --execute erases, the data left behind by contacts, assistants and channels deleted before erasure existed';

    public function __construct(
        private readonly TenantRepositoryInterface $tenants,
        private readonly TenantSwitcher $tenantSwitcher,
        private readonly OrphanSweep $sweep,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $slug = $this->option('tenant');

        if (is_string($slug) && '' !== $slug) {
            $tenant = $this->tenants->findBySlug($slug);

            if (null === $tenant) {
                $this->error('No such tenant.');

                return self::FAILURE;
            }

            $tenants = [$tenant];
        } else {
            $tenants = array_values($this->tenants->findAllActive());
        }

        $execute = (bool) $this->option('execute');

        if ($execute && $this->input->isInteractive()) {
            $this->line('Dry run before erasing:');
            $failed = $this->countAll($tenants);

            if ($failed > 0 || ! $this->confirm('Erase all of this? It cannot be undone.', false)) {
                $this->line('Nothing was erased.');

                return self::FAILURE;
            }
        } elseif (! $execute) {
            return $this->countAll($tenants) > 0 ? self::FAILURE : self::SUCCESS;
        }

        return $this->beginAll($tenants) > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @param  list<TenantInterface>  $tenants
     *
     * @return int how many tenants failed
     */
    private function countAll(array $tenants): int
    {
        $failed = 0;

        foreach ($tenants as $tenant) {
            try {
                $counts = $this->tenantSwitcher->runForTenant($tenant, fn () => $this->sweep->count($tenant->getId()));
            } catch (Throwable $throwable) {
                $this->line("✘ {$tenant->getSlug()}: " . $throwable::class);
                ++$failed;

                continue;
            }

            $this->line("✔ {$tenant->getSlug()}: " . implode(' ', array_map(
                static fn (string $key, int|float $value): string => "{$key}={$value}",
                array_keys($counts->toArray()),
                array_values($counts->toArray()),
            )));
        }

        return $failed;
    }

    /**
     * @param  list<TenantInterface>  $tenants
     *
     * @return int how many tenants failed
     */
    private function beginAll(array $tenants): int
    {
        $failed = 0;

        foreach ($tenants as $tenant) {
            try {
                $erasure = $this->tenantSwitcher->runForTenant($tenant, fn () => $this->sweep->begin($tenant->getId()));
            } catch (Throwable $throwable) {
                $this->line("✘ {$tenant->getSlug()}: " . $throwable::class);
                ++$failed;

                continue;
            }

            if (ErasureStatus::Failed === $erasure->status) {
                // A sweep that gave up is not started again from here: resuming it is the operator's call.
                $this->line("✘ {$tenant->getSlug()}: the sweep {$erasure->getKey()} under way has failed; run `erasures:resume --id={$erasure->getKey()}`");
                ++$failed;

                continue;
            }

            $this->line("✔ {$tenant->getSlug()}: erasure {$erasure->getKey()} ({$erasure->status->value})");
        }

        return $failed;
    }
}
