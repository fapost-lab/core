<?php

declare(strict_types=1);

namespace Tests\Feature\DataExport;

use App\Domains\Staff\Jobs\SendWorkspaceExportNoticeJob;
use App\Domains\Tenancy\Contracts\TenantRepositoryInterface;
use App\Domains\Tenancy\Services\TenantSwitcher;
use App\Infrastructure\DataExport\Enums\ExportStatus;
use App\Infrastructure\DataExport\Jobs\PruneWorkspaceExportsJob;
use App\Infrastructure\DataExport\WorkspaceExport;
use App\Infrastructure\DataExport\WorkspaceExports;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;

/**
 * The hourly sweep: an expired archive loses its file and its record, a build that outlived its deadline is marked
 * stalled, a file no record names is deleted once it is old enough that no build can own it, and staging directories left
 * by a dead worker go. A live export is never touched.
 */
final class PruneWorkspaceExportsJobTest extends DataExportTestCase
{
    public function test_an_expired_ready_export_loses_its_file_and_its_record_and_a_live_one_keeps_both(): void
    {
        $expired = $this->readyExport('expired', CarbonImmutable::now()->subMinute());

        $this->sweep();

        $this->assertNull(WorkspaceExport::query()->find($expired->getKey()));
        $this->assertFalse($this->installationHas((string) $expired->path));

        $live = $this->readyExport('live', CarbonImmutable::now()->addDays(3));

        $this->sweep();

        $this->assertNotNull(WorkspaceExport::query()->find($live->getKey()));
        $this->assertTrue($this->installationHas((string) $live->path));
    }

    public function test_a_build_past_its_deadline_is_marked_stalled_and_its_file_deleted(): void
    {
        Queue::fake([SendWorkspaceExportNoticeJob::class]);
        $stalled = $this->exportRecord(ExportStatus::Building, attributes: ['deadline_at' => CarbonImmutable::now()->subMinute()]);
        $key     = 'tenants/' . self::TENANT_ID . '/exports/' . $stalled->getKey() . '.zip';
        $this->storeOnInstallationDisk($key, 'half');

        $this->sweep();

        $stalled->refresh();

        $this->assertSame(ExportStatus::Failed, $stalled->status);
        $this->assertSame('stalled', $stalled->failure);
        $this->assertFalse($this->installationHas($key));
        Queue::assertPushed(SendWorkspaceExportNoticeJob::class, static fn (SendWorkspaceExportNoticeJob $mail): bool => SendWorkspaceExportNoticeJob::FAILED === $mail->kind);
    }

    public function test_a_queued_export_waiting_behind_others_for_hours_is_not_stalled(): void
    {
        Queue::fake();
        $waiting = $this->app->make(WorkspaceExports::class)->request((string) $this->admin()->getKey(), $this->tenant());

        $this->travel(3)->hours();
        $this->sweep();

        $this->assertSame(ExportStatus::Queued, $waiting->refresh()->status);
        $this->assertTrue($this->app->make(WorkspaceExports::class)->lease((string) $waiting->getKey()), 'Its build still starts when the worker reaches it.');

        $this->travel(61)->minutes();
        $this->sweep();

        $this->assertSame(ExportStatus::Failed, $waiting->refresh()->status, 'A build that outlives its lease deadline is stalled.');
    }

    public function test_a_build_inside_its_deadline_is_left_alone(): void
    {
        $building = $this->exportRecord(ExportStatus::Building);

        $this->sweep();

        $this->assertSame(ExportStatus::Building, $building->refresh()->status);
    }

    public function test_an_old_failed_record_is_dropped_and_a_recent_one_kept(): void
    {
        $old = $this->exportRecord(ExportStatus::Failed, attributes: ['finished_at' => CarbonImmutable::now()->subDays(8)]);

        $this->sweep();

        $this->assertNull(WorkspaceExport::query()->find($old->getKey()));

        $recent = $this->exportRecord(ExportStatus::Failed, attributes: ['finished_at' => CarbonImmutable::now()->subDay()]);

        $this->sweep();

        $this->assertNotNull(WorkspaceExport::query()->find($recent->getKey()));
    }

    public function test_an_unreferenced_file_is_deleted_once_old_and_not_before(): void
    {
        $oldKey   = 'tenants/' . self::TENANT_ID . '/exports/orphan-old.zip';
        $freshKey = 'tenants/' . self::TENANT_ID . '/exports/orphan-fresh.zip';
        $this->storeOnInstallationDisk($oldKey, 'x');
        $this->storeOnInstallationDisk($freshKey, 'x');
        touch($this->installationPath($oldKey), time() - 4 * 3600);

        $kept = $this->readyExport('referenced', CarbonImmutable::now()->addDay());
        touch($this->installationPath((string) $kept->path), time() - 10 * 3600);

        $this->sweep();

        $this->assertFalse($this->installationHas($oldKey));
        $this->assertTrue($this->installationHas($freshKey), 'A build in flight may own a young file.');
        $this->assertTrue($this->installationHas((string) $kept->path), 'A file a ready record names is never an orphan.');
    }

    public function test_staging_directories_of_dead_workers_are_removed_when_old(): void
    {
        File::ensureDirectoryExists($this->staging . '/old');
        File::ensureDirectoryExists($this->staging . '/young');
        touch($this->staging . '/old', time() - 4 * 3600);

        $this->sweep();

        $this->assertDirectoryDoesNotExist($this->staging . '/old');
        $this->assertDirectoryExists($this->staging . '/young');
    }

    public function test_the_command_queues_the_sweep_on_the_export_queue(): void
    {
        Queue::fake();

        Artisan::call('exports:prune');

        Queue::assertPushed(PruneWorkspaceExportsJob::class, static fn (PruneWorkspaceExportsJob $job): bool => 'data.export' === $job->queue && 'redis-long' === $job->connection);
    }

    public function test_the_command_runs_the_sweep_here_with_now(): void
    {
        $expired = $this->readyExport('via-command', CarbonImmutable::now()->subMinute());

        Artisan::call('exports:prune', ['--now' => true]);

        $this->assertNull(WorkspaceExport::query()->find($expired->getKey()));
    }

    public function test_the_sweep_is_scheduled_hourly(): void
    {
        $event = collect($this->app->make(\Illuminate\Console\Scheduling\Schedule::class)->events())
            ->first(static fn ($event): bool => str_contains((string) $event->command, 'exports:prune'));

        $this->assertNotNull($event);
        $this->assertSame('0 * * * *', $event->expression);
    }

    private function readyExport(string $name, CarbonImmutable $expiresAt): WorkspaceExport
    {
        $export = $this->exportRecord(ExportStatus::Ready, attributes: ['expires_at' => $expiresAt]);
        $key    = 'tenants/' . self::TENANT_ID . '/exports/' . $export->getKey() . '.zip';
        $this->storeOnInstallationDisk($key, $name);
        $export->forceFill(['path' => $key])->save();

        return $export;
    }

    private function sweep(): void
    {
        (new PruneWorkspaceExportsJob())->handle($this->app->make(TenantRepositoryInterface::class), $this->app->make(TenantSwitcher::class));
    }
}
