<?php

declare(strict_types=1);

namespace App\Console\Commands\Flow;

use App\Domains\Flow\Orchestration\FormTimeoutSweeper;
use App\Domains\Tenancy\Contracts\TenantRepositoryInterface;
use App\Domains\Tenancy\Services\TenantAccessStates;
use App\Domains\Tenancy\Services\TenantSwitcher;
use Illuminate\Console\Command;
use Throwable;

/**
 * Moves sessions whose form link expired without an answer down the `form` node's `timeout` exit, across every active
 * tenant that is not stopped. Wired to the scheduler in {@see routes/console.php} to run every minute. Exit code is
 * always 0 — a per-tenant failure is logged and the loop continues.
 */
final class SweepFormTimeoutsCommand extends Command
{
    /** @var string */
    protected $signature = 'flow:sweep-form-timeouts';

    /** @var string */
    protected $description = 'Move sessions whose form link expired without an answer through the form node\'s timeout exit';

    public function __construct(
        private readonly TenantRepositoryInterface $tenants,
        private readonly TenantSwitcher $switcher,
        private readonly TenantAccessStates $accessStates,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        foreach ($this->tenants->findAllActive() as $tenant) {
            $slug = $tenant->getSlug();

            try {
                // Moving a session on is runtime work a stopped tenant must not do. Skipping only delays it: the expiry
                // is absolute, so the first sweep after the tenant is active again catches everything due meanwhile.
                if ($this->accessStates->stateFor($tenant->getId())->isStopped()) {
                    continue;
                }

                $this->switcher->runForTenant($tenant, function () use ($slug): void {
                    $report = app(FormTimeoutSweeper::class)->sweep();

                    if ($report['timed_out'] > 0 || $report['skipped'] > 0) {
                        $this->line(sprintf(
                            '✔ %s: timed_out=%d, skipped=%d',
                            $slug,
                            $report['timed_out'],
                            $report['skipped'],
                        ));
                    }
                });
            } catch (Throwable $exception) {
                $this->line("✘ {$slug}: {$exception->getMessage()}");
            }
        }

        return self::SUCCESS;
    }
}
