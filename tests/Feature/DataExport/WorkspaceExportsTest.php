<?php

declare(strict_types=1);

namespace Tests\Feature\DataExport;

use App\Domains\Audit\Models\ActivityEntry;
use App\Domains\Staff\Enums\RoleEnum;
use App\Domains\Staff\Models\User;
use App\Domains\Staff\Services\PlatformSupportUserService;
use App\Infrastructure\DataExport\Enums\ExportStatus;
use App\Infrastructure\DataExport\Exceptions\ExportNotDownloadableException;
use App\Infrastructure\DataExport\Jobs\BuildWorkspaceExportJob;
use App\Infrastructure\DataExport\WorkspaceExport;
use App\Infrastructure\DataExport\WorkspaceExports;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Queue;

/**
 * The service behind the export page: one active export per tenant, the administrator check, the queued build, the
 * conditional status moves and the audit entries.
 */
final class WorkspaceExportsTest extends DataExportTestCase
{
    public function test_an_admin_asks_and_the_build_is_queued_on_the_export_queue_once(): void
    {
        Queue::fake();
        $admin = $this->admin();

        $export = $this->app->make(WorkspaceExports::class)->request((string) $admin->getKey(), $this->tenant());

        $this->assertTrue($export->wasRecentlyCreated);
        $this->assertSame(ExportStatus::Queued, $export->status);
        $this->assertSame($admin->email, $export->requested_by_email);
        $this->assertTrue($export->deadline_at->gt(CarbonImmutable::now()->addHour()));

        Queue::assertPushed(BuildWorkspaceExportJob::class, static fn (BuildWorkspaceExportJob $job): bool => 'data.export' === $job->queue
            && 'redis-long' === $job->connection
            && $job->exportId === (string) $export->getKey()
            && 1 === $job->tries
            && 1500 === $job->timeout);
    }

    public function test_asking_again_returns_the_active_export_and_queues_nothing(): void
    {
        Queue::fake();
        $service = $this->app->make(WorkspaceExports::class);
        $admin   = (string) $this->admin()->getKey();

        $first  = $service->request($admin, $this->tenant());
        $second = $service->request($admin, $this->tenant());

        $this->assertTrue($first->is($second));
        $this->assertFalse($second->wasRecentlyCreated);
        $this->assertSame(1, WorkspaceExport::query()->count());
        Queue::assertPushed(BuildWorkspaceExportJob::class, 1);
    }

    public function test_a_second_active_record_is_refused_by_the_table_itself(): void
    {
        $this->exportRecord(ExportStatus::Building);

        $this->expectException(\Illuminate\Database\UniqueConstraintViolationException::class);

        $this->exportRecord(ExportStatus::Queued);
    }

    public function test_a_failed_export_does_not_block_a_new_one_and_a_ready_one_does(): void
    {
        Queue::fake();
        $service = $this->app->make(WorkspaceExports::class);
        $admin   = (string) $this->admin()->getKey();

        $failed = $this->exportRecord(ExportStatus::Failed);
        $fresh  = $service->request($admin, $this->tenant());

        $this->assertSame(ExportStatus::Queued, $fresh->status);
        $this->assertNull(WorkspaceExport::query()->find($failed->getKey()), 'The old failure is history once asked again.');
        $this->assertSame(1, WorkspaceExport::query()->count());

        $fresh->forceFill(['status' => ExportStatus::Ready])->save();

        $this->assertTrue($service->request($admin, $this->tenant())->is($fresh));
    }

    public function test_an_expired_archive_the_sweep_has_not_reached_does_not_keep_a_new_export_out(): void
    {
        Queue::fake();
        $service = $this->app->make(WorkspaceExports::class);
        $expired = $this->exportRecord(ExportStatus::Ready, attributes: ['expires_at' => CarbonImmutable::now()->subMinute()]);
        $key     = 'tenants/' . self::TENANT_ID . '/exports/' . $expired->getKey() . '.zip';
        $this->storeOnInstallationDisk($key, 'old');
        $expired->forceFill(['path' => $key])->save();

        $fresh = $service->request((string) $this->admin()->getKey(), $this->tenant());

        $this->assertTrue($fresh->wasRecentlyCreated);
        $this->assertFalse($fresh->is($expired));
        $this->assertSame(ExportStatus::Queued, $fresh->status);
        $this->assertNull(WorkspaceExport::query()->find($expired->getKey()));
        $this->assertFalse($this->installationHas($key));
        Queue::assertPushed(BuildWorkspaceExportJob::class, 1);
    }

    public function test_asking_again_forgets_an_earlier_failure_and_deleting_the_file_leaves_no_old_failure_behind(): void
    {
        Queue::fake();
        $service = $this->app->make(WorkspaceExports::class);
        $failed  = $this->exportRecord(ExportStatus::Failed);

        $fresh = $service->request((string) $this->admin()->getKey(), $this->tenant());

        $this->assertNull(WorkspaceExport::query()->find($failed->getKey()));
        $this->assertSame(1, WorkspaceExport::query()->count());

        $service->lease((string) $fresh->getKey());
        $service->markReady((string) $fresh->getKey(), 'tenants/x/exports/y.zip', 1, []);
        $this->exportRecord(ExportStatus::Failed);

        $this->assertTrue($service->discard($fresh->refresh()));
        $this->assertNull($service->current(), 'The page is back to its first state.');
    }

    public function test_only_an_admin_of_the_workspace_may_ask_the_support_user_and_staff_may_not(): void
    {
        $service = $this->app->make(WorkspaceExports::class);
        $editor  = User::factory()->create();
        $editor->assignRole(RoleEnum::ContentManager->value);
        $support = $this->app->make(PlatformSupportUserService::class)->ensure();

        $this->assertTrue($service->mayManage((string) $this->admin()->getKey()));
        $this->assertFalse($service->mayManage((string) $editor->getKey()));
        $this->assertFalse($service->mayManage((string) $support->getKey()));
        $this->assertFalse($service->mayManage('not-a-uuid'));

        $this->expectException(AuthorizationException::class);

        $service->request((string) $support->getKey(), $this->tenant());
    }

    public function test_the_status_moves_only_forward_and_only_once(): void
    {
        $service = $this->app->make(WorkspaceExports::class);
        $export  = $this->exportRecord();
        $id      = (string) $export->getKey();

        $this->assertFalse($service->markReady($id, 'k', 1, []), 'A queued export is not ready.');
        $this->assertTrue($service->lease($id));
        $this->assertFalse($service->lease($id), 'A second worker cannot take it.');
        $this->assertSame(1, $export->refresh()->attempts);

        $this->assertTrue($service->markReady($id, "tenants/{$this->tenant()->getId()}/exports/{$id}.zip", 10, ['entities' => []]));
        $this->assertFalse($service->markFailed($id, 'stalled'), 'A ready export is not failed afterwards.');

        $export->refresh();

        $this->assertSame(ExportStatus::Ready, $export->status);
        $this->assertTrue($export->expires_at->between(CarbonImmutable::now()->addDays(6), CarbonImmutable::now()->addDays(8)));
        $this->assertSame(['entities' => []], $export->counts);
    }

    public function test_asking_downloading_and_deleting_are_audited_without_the_file_or_a_value(): void
    {
        Queue::fake();
        $service = $this->app->make(WorkspaceExports::class);
        $export  = $service->request((string) $this->admin()->getKey(), $this->tenant());
        $id      = (string) $export->getKey();

        $key = "tenants/" . self::TENANT_ID . "/exports/{$id}.zip";
        $this->storeOnInstallationDisk($key, 'zip-bytes');
        $service->lease($id);
        $service->markReady($id, $key, 9, []);

        $stream = $service->openDownload($export->refresh());
        $this->assertSame('zip-bytes', stream_get_contents($stream));
        fclose($stream);

        $this->assertTrue($service->discard($export->refresh()));
        $this->assertFalse($this->installationHas($key));
        $this->assertNull($service->find($id));

        $this->assertSame(
            ['data_export.requested', 'data_export.downloaded', 'data_export.deleted'],
            ActivityEntry::query()->orderBy('created_at')->orderBy('id')->pluck('description')->all(),
        );
    }

    public function test_a_file_is_refused_when_not_ready_expired_or_gone(): void
    {
        $service = $this->app->make(WorkspaceExports::class);

        $queued = $this->exportRecord();
        $this->assertNotDownloadable($service, $queued);
        $queued->delete();

        $expired = $this->exportRecord(ExportStatus::Failed);
        $expired->forceFill(['status' => ExportStatus::Ready, 'path' => 'tenants/x/exports/y.zip', 'expires_at' => CarbonImmutable::now()->subMinute()])->save();
        $this->assertNotDownloadable($service, $expired);

        $expired->forceFill(['expires_at' => CarbonImmutable::now()->addDay()])->save();
        $this->assertNotDownloadable($service, $expired, 'The file is gone from the disk.');
    }

    public function test_a_build_in_progress_cannot_be_discarded(): void
    {
        $service = $this->app->make(WorkspaceExports::class);
        $export  = $this->exportRecord(ExportStatus::Building);

        $this->assertFalse($service->discard($export));
        $this->assertSame(1, WorkspaceExport::query()->count());
    }

    private function assertNotDownloadable(WorkspaceExports $service, WorkspaceExport $export, string $message = ''): void
    {
        try {
            $service->openDownload($export);
            $this->fail('The download should be refused. ' . $message);
        } catch (ExportNotDownloadableException) {
            $this->addToAssertionCount(1);
        }
    }
}
