<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Infrastructure\DataExport\Jobs\PruneWorkspaceExportsJob;
use Illuminate\Console\Command;

/**
 * Queues the sweep of workspace exports: expired archives, stalled builds and orphaned files. `--now` runs it here
 * instead, for an operator; the staging directories it clears are then those of this machine.
 */
final class PruneWorkspaceExportsCommand extends Command
{
    /** @var string */
    protected $signature = 'exports:prune {--now : Run the sweep in this process instead of queueing it}';

    /** @var string */
    protected $description = 'Deletes expired workspace export archives, stalled builds and orphaned files';

    public function handle(): int
    {
        if (true === $this->option('now')) {
            PruneWorkspaceExportsJob::dispatchSync();
        } else {
            PruneWorkspaceExportsJob::dispatch();
        }

        $this->info('Workspace export sweep ' . (true === $this->option('now') ? 'done.' : 'queued.'));

        return self::SUCCESS;
    }
}
