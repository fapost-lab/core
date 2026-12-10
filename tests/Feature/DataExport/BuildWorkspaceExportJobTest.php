<?php

declare(strict_types=1);

namespace Tests\Feature\DataExport;

use App\Domains\Contact\Models\Contact;
use App\Domains\Staff\Jobs\SendWorkspaceExportNoticeJob;
use App\Domains\Tenancy\Contracts\TenantRepositoryInterface;
use App\Domains\Tenancy\Models\Tenant;
use App\Domains\Tenancy\Models\TenantStatus;
use App\Domains\Tenancy\Services\TenantSwitcher;
use App\Infrastructure\DataExport\Enums\ExportStatus;
use App\Infrastructure\DataExport\ExportArchiveBuilder;
use App\Infrastructure\DataExport\Jobs\BuildWorkspaceExportJob;
use App\Infrastructure\DataExport\WorkspaceExport;
use Carbon\CarbonImmutable;
use Fapost\Foundation\Tenancy\Contracts\TenantAccessModeInterface;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Mockery;
use RuntimeException;
use Tests\Support\FakeTenantAccessMode;

/**
 * One build, start to end: leased, built, uploaded to the installation's disk, checked against the landlord and only
 * then marked ready with a mail. The deletion of the tenant does not wait for it, so the order after the upload is what
 * these tests hold: a tenant removed meanwhile leaves no archive, no ready record and no mail.
 */
final class BuildWorkspaceExportJobTest extends DataExportTestCase
{
    public function test_a_queued_export_is_built_uploaded_and_marked_ready_with_a_mail(): void
    {
        Queue::fake([SendWorkspaceExportNoticeJob::class]);
        Contact::factory()->forTenant(self::TENANT_ID)->create();
        $export = $this->exportRecord();

        $this->build($export);

        $export->refresh();
        $key = 'tenants/' . self::TENANT_ID . '/exports/' . $export->getKey() . '.zip';

        $this->assertSame(ExportStatus::Ready, $export->status);
        $this->assertSame($key, $export->path);
        $this->assertTrue($this->installationHas($key));
        $this->assertGreaterThan(0, $export->size_bytes);
        $this->assertSame(1, $export->counts['entities']['contacts']);
        $this->assertSame(1, $export->attempts);
        $this->assertTrue($export->expires_at->between(CarbonImmutable::now()->addDays(6), CarbonImmutable::now()->addDays(8)));
        $this->assertDirectoryDoesNotExist(ExportArchiveBuilder::workingDirectory((string) $export->getKey()), 'The staging directory is removed.');

        Queue::assertPushed(SendWorkspaceExportNoticeJob::class, static fn (SendWorkspaceExportNoticeJob $mail): bool => SendWorkspaceExportNoticeJob::READY === $mail->kind
            && $mail->email === $export->requested_by_email
            && $mail->userId === $export->requested_by
            && 'messaging.system' === $mail->queue);
    }

    public function test_a_mail_that_cannot_be_queued_does_not_turn_a_ready_export_into_a_failure(): void
    {
        $dispatcher = Mockery::mock(\Illuminate\Contracts\Bus\Dispatcher::class);
        $dispatcher->shouldReceive('dispatch')->andThrow(new RuntimeException('queue down'));
        $this->app->instance(\Illuminate\Contracts\Bus\Dispatcher::class, $dispatcher);
        $export = $this->exportRecord();

        $job = new BuildWorkspaceExportJob(self::TENANT_ID, (string) $export->getKey());
        $job->handle($this->app->make(TenantRepositoryInterface::class), $this->app->make(TenantSwitcher::class));

        $export->refresh();

        $this->assertSame(ExportStatus::Ready, $export->status);
        $this->assertTrue($this->installationHas((string) $export->path), 'The archive stays: nothing failed.');
    }

    public function test_a_stopped_tenant_still_builds(): void
    {
        Queue::fake([SendWorkspaceExportNoticeJob::class]);
        $this->app->instance(TenantAccessModeInterface::class, FakeTenantAccessMode::stopped());
        $export = $this->exportRecord();

        $this->build($export);

        $this->assertSame(ExportStatus::Ready, $export->refresh()->status);
    }

    public function test_the_job_is_on_its_own_queue_and_connection_and_never_retried(): void
    {
        $job = new BuildWorkspaceExportJob(self::TENANT_ID, 'x');

        $this->assertSame('data.export', $job->queue);
        $this->assertSame('redis-long', $job->connection);
        $this->assertSame(1, $job->tries);
        $this->assertSame(1500, $job->timeout);
        $this->assertGreaterThan($job->timeout, (int) config('queue.connections.redis-long.retry_after'));
        $this->assertSame('redis-long', config('horizon.defaults.exports.connection'));
        $this->assertSame(['data.export'], config('horizon.defaults.exports.queue'));
        $this->assertSame(1500, config('horizon.defaults.exports.timeout'));
        $this->assertSame(1, config('horizon.defaults.exports.tries'));
        $this->assertSame(1, config('horizon.defaults.exports.maxProcesses'));
        $this->assertSame(10, config('horizon.defaults.exports.nice'));
        $this->assertSame(256, config('horizon.defaults.exports.memory'));
    }

    public function test_a_tenant_that_stops_being_served_after_the_upload_leaves_no_archive_no_ready_record_and_no_mail(): void
    {
        Queue::fake([SendWorkspaceExportNoticeJob::class]);
        $export = $this->exportRecord();
        $key    = 'tenants/' . self::TENANT_ID . '/exports/' . $export->getKey() . '.zip';

        $this->runWith($export, $this->repositoryAnswering($this->tenantWithStatus(TenantStatus::Active), $this->tenantWithStatus(TenantStatus::Inactive)));

        $this->assertFalse($this->installationHas($key), 'The archive uploaded a moment ago is deleted.');
        $this->assertNotSame(ExportStatus::Ready, $export->refresh()->status);
        $this->assertNull($export->path);
        Queue::assertNothingPushed();
        $this->assertDirectoryDoesNotExist(ExportArchiveBuilder::workingDirectory((string) $export->getKey()));
    }

    public function test_a_tenant_that_is_gone_after_the_upload_is_handled_the_same_way(): void
    {
        Queue::fake([SendWorkspaceExportNoticeJob::class]);
        $export = $this->exportRecord();
        $key    = 'tenants/' . self::TENANT_ID . '/exports/' . $export->getKey() . '.zip';

        $this->runWith($export, $this->repositoryAnswering($this->tenantWithStatus(TenantStatus::Active), null));

        $this->assertFalse($this->installationHas($key));
        $this->assertNotSame(ExportStatus::Ready, $export->refresh()->status);
        Queue::assertNothingPushed();
    }

    public function test_a_tenant_that_no_longer_exists_ends_the_job_quietly(): void
    {
        Queue::fake([SendWorkspaceExportNoticeJob::class]);
        $export = $this->exportRecord();

        $this->runWith($export, $this->repositoryAnswering(null));

        $this->assertSame(ExportStatus::Queued, $export->refresh()->status);
        Queue::assertNothingPushed();
        $this->assertDirectoryDoesNotExist($this->staging);
    }

    public function test_an_export_another_worker_has_taken_is_not_built_twice(): void
    {
        Queue::fake([SendWorkspaceExportNoticeJob::class]);
        $export = $this->exportRecord(ExportStatus::Building);

        $this->build($export);

        $this->assertSame(ExportStatus::Building, $export->refresh()->status);
        Queue::assertNothingPushed();
    }

    public function test_a_workspace_over_the_ceiling_fails_with_the_size_limit_code_and_tells_who_asked(): void
    {
        Queue::fake([SendWorkspaceExportNoticeJob::class]);
        config(['data_export.max_bytes' => 100]);
        Contact::factory()->forTenant(self::TENANT_ID)->count(5)->create(['attributes' => ['note' => str_repeat('x', 100)]]);
        $export = $this->exportRecord();

        $this->build($export);

        $export->refresh();

        $this->assertSame(ExportStatus::Failed, $export->status);
        $this->assertSame('size_limit', $export->failure);
        $this->assertFalse($this->installationHas('tenants/' . self::TENANT_ID . '/exports/' . $export->getKey() . '.zip'));
        Queue::assertPushed(SendWorkspaceExportNoticeJob::class, static fn (SendWorkspaceExportNoticeJob $mail): bool => SendWorkspaceExportNoticeJob::FAILED === $mail->kind && $mail->tooLarge);
        $this->assertDirectoryDoesNotExist(ExportArchiveBuilder::workingDirectory((string) $export->getKey()));
    }

    public function test_a_crash_records_only_the_class_of_the_exception_and_removes_what_was_left(): void
    {
        Queue::fake([SendWorkspaceExportNoticeJob::class]);
        $export = $this->exportRecord();
        $id     = (string) $export->getKey();

        $this->app->bind(ExportArchiveBuilder::class, static fn (): ExportArchiveBuilder => throw new RuntimeException('secret value: hunter2'));

        $job = new BuildWorkspaceExportJob(self::TENANT_ID, $id);

        try {
            $job->handle($this->app->make(TenantRepositoryInterface::class), $this->app->make(TenantSwitcher::class));
            $this->fail('The build should have failed.');
        } catch (RuntimeException $exception) {
            // A leftover archive and staging directory, as a worker killed mid-way would leave.
            $this->storeOnInstallationDisk('tenants/' . self::TENANT_ID . "/exports/{$id}.zip", 'half');
            File::ensureDirectoryExists(ExportArchiveBuilder::workingDirectory($id));

            $job->failed($exception);
        }

        $export->refresh();

        $this->assertSame(ExportStatus::Failed, $export->status);
        $this->assertSame(RuntimeException::class, $export->failure, 'Never the message: it may quote a value.');
        $this->assertFalse($this->installationHas('tenants/' . self::TENANT_ID . "/exports/{$id}.zip"));
        $this->assertDirectoryDoesNotExist(ExportArchiveBuilder::workingDirectory($id));
        Queue::assertPushed(SendWorkspaceExportNoticeJob::class, static fn (SendWorkspaceExportNoticeJob $mail): bool => SendWorkspaceExportNoticeJob::FAILED === $mail->kind && ! $mail->tooLarge);
    }

    public function test_a_failure_after_the_export_became_ready_keeps_its_archive(): void
    {
        Queue::fake([SendWorkspaceExportNoticeJob::class]);
        $export = $this->exportRecord(ExportStatus::Ready, attributes: ['expires_at' => CarbonImmutable::now()->addDays(7)]);
        $key    = 'tenants/' . self::TENANT_ID . '/exports/' . $export->getKey() . '.zip';
        $this->storeOnInstallationDisk($key, 'done');
        $export->forceFill(['path' => $key])->save();

        (new BuildWorkspaceExportJob(self::TENANT_ID, (string) $export->getKey()))->failed(new RuntimeException());

        $this->assertSame(ExportStatus::Ready, $export->refresh()->status);
        $this->assertTrue($this->installationHas($key), 'A late failure never deletes a file the page offers.');
        Queue::assertNothingPushed();
    }

    public function test_a_failure_tells_nobody_when_the_tenant_is_no_longer_served(): void
    {
        Queue::fake([SendWorkspaceExportNoticeJob::class]);
        $export = $this->exportRecord(ExportStatus::Building);

        $this->app->instance(TenantRepositoryInterface::class, $this->repositoryAnswering($this->tenantWithStatus(TenantStatus::Inactive)));

        (new BuildWorkspaceExportJob(self::TENANT_ID, (string) $export->getKey()))->failed(new RuntimeException());

        Queue::assertNothingPushed();
    }

    private function build(WorkspaceExport $export): void
    {
        $this->runWith($export, $this->app->make(TenantRepositoryInterface::class));
    }

    private function runWith(WorkspaceExport $export, TenantRepositoryInterface $tenants): void
    {
        (new BuildWorkspaceExportJob(self::TENANT_ID, (string) $export->getKey()))->handle($tenants, $this->app->make(TenantSwitcher::class));
    }

    /**
     * A landlord that answers the given tenants one after another, the last one for every further question.
     */
    private function repositoryAnswering(?Tenant ...$answers): TenantRepositoryInterface
    {
        $repository = Mockery::mock(TenantRepositoryInterface::class);
        $repository->shouldReceive('findById')->andReturnUsing(function () use (&$answers): ?Tenant {
            return count($answers) > 1 ? array_shift($answers) : ($answers[0] ?? null);
        });

        return $repository;
    }

    private function tenantWithStatus(TenantStatus $status): Tenant
    {
        $tenant         = Tenant::on('landlord')->findOrFail(self::TENANT_ID);
        $tenant->status = $status;

        return $tenant;
    }
}
