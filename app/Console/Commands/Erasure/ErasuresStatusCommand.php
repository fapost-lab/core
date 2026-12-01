<?php

declare(strict_types=1);

namespace App\Console\Commands\Erasure;

use App\Domains\Tenancy\Contracts\TenantRepositoryInterface;
use App\Domains\Tenancy\Services\TenantSwitcher;
use App\Infrastructure\Erasure\DataErasure;
use Illuminate\Console\Command;
use Throwable;

/**
 * Lists the erasures of deleted owners, newest first: the erasure's id (what `erasures:resume --id` takes), the owner's
 * type and bare id, the state, the step the job is at, what it erased and the class of the last failure. Shows nothing
 * that identifies a person.
 */
final class ErasuresStatusCommand extends Command
{
    /** @var string */
    protected $signature = 'erasures:status {--tenant= : Slug of one tenant; every active tenant when omitted} {--limit=50 : How many erasures to list per tenant}';

    /** @var string */
    protected $description = 'Lists the erasures of deleted contacts, assistants and channels and how far each has got';

    public function __construct(
        private readonly TenantRepositoryInterface $tenants,
        private readonly TenantSwitcher $tenantSwitcher,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $slug = $this->option('tenant');

        if (is_string($slug) && '' !== $slug) {
            $tenant  = $this->tenants->findBySlug($slug);
            $tenants = null === $tenant ? [] : [$tenant];

            if (null === $tenant) {
                $this->error('No such tenant.');

                return self::FAILURE;
            }
        } else {
            $tenants = array_values($this->tenants->findAllActive());
        }

        $limit  = max(1, (int) $this->option('limit'));
        $failed = 0;

        foreach ($tenants as $tenant) {
            try {
                $rows = $this->tenantSwitcher->runForTenant($tenant, fn (): array => $this->rows($limit));
            } catch (Throwable $throwable) {
                $this->line("✘ {$tenant->getSlug()}: " . $throwable::class);
                ++$failed;

                continue;
            }

            $this->line($tenant->getSlug() . ': ' . count($rows) . ' erasure(s)');

            if ([] !== $rows) {
                $this->table(['Erasure id', 'Owner', 'Owner id', 'Status', 'Step', 'Counts', 'Attempts', 'Last error'], $rows);
            }
        }

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @return list<array<int, string>>
     */
    private function rows(int $limit): array
    {
        return DataErasure::query()
            ->orderByDesc('requested_at')
            ->limit($limit)
            ->get()
            ->map(static fn (DataErasure $erasure): array => [
                (string) $erasure->getKey(),
                $erasure->owner_type->value,
                $erasure->owner_id,
                $erasure->status->value,
                $erasure->step ?? '-',
                implode(' ', array_map(
                    static fn (string $key, int $value): string => "{$key}={$value}",
                    array_keys($erasure->counts ?? []),
                    array_values($erasure->counts ?? []),
                )),
                (string) $erasure->attempts,
                $erasure->last_error ?? '-',
            ])
            ->all();
    }
}
