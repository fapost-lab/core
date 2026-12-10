<?php

declare(strict_types=1);

namespace Tests\Feature\DataExport;

use App\Domains\Media\Storage\TenantMediaDisk;
use App\Domains\Staff\Enums\RoleEnum;
use App\Domains\Staff\Models\User;
use App\Domains\Tenancy\Contracts\TenantInterface;
use App\Domains\Tenancy\Contracts\TenantRepositoryInterface;
use App\Infrastructure\DataExport\Enums\ExportStatus;
use App\Infrastructure\DataExport\WorkspaceExport;
use Carbon\CarbonImmutable;
use Database\Seeders\TenantAclSeeder;
use Illuminate\Support\Facades\File;
use Tests\Feature\FeatureTestCase;
use ZipArchive;

/**
 * Shared set-up of the data export tests: a staging directory of the test's own, the roles, an installation disk of
 * the test's own (so parallel processes never share a tenant's files) that is cleaned afterwards, and helpers to make
 * an admin, an export record and to open a built archive.
 */
abstract class DataExportTestCase extends FeatureTestCase
{
    protected const string TENANT_ID = '00000000-0000-0000-0000-000000000001';

    protected string $staging;

    protected function setUp(): void
    {
        parent::setUp();

        $this->staging = sys_get_temp_dir() . '/fapost-export-test-' . bin2hex(random_bytes(4));

        config(['data_export.tmp_path' => $this->staging, 'data_export.free_margin_bytes' => 0]);

        // The installation disk of this test alone: every test uses the same tenant id, and a shared `storage/app` lets
        // a test in another parallel process delete this one's files (its tearDown, or the prune of "orphans").
        $this->app->instance(TenantMediaDisk::class, new TenantMediaDisk($this->staging . '-disk'));
        $this->seed(TenantAclSeeder::class);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->staging);
        File::deleteDirectory($this->staging . '-disk');

        parent::tearDown();
    }

    protected function admin(): User
    {
        $user = User::factory()->create();
        $user->assignRole(RoleEnum::Admin->value);

        return $user;
    }

    protected function tenant(): TenantInterface
    {
        return $this->app->make(TenantRepositoryInterface::class)->getById(self::TENANT_ID);
    }

    protected function exportRecord(ExportStatus $status = ExportStatus::Queued, ?User $by = null, array $attributes = []): WorkspaceExport
    {
        $by ??= $this->admin();

        return WorkspaceExport::query()->create([
            'tenant_id'          => self::TENANT_ID,
            'requested_by'       => $by->getKey(),
            'requested_by_email' => $by->email,
            'status'             => $status,
            'requested_at'       => CarbonImmutable::now('UTC'),
            'deadline_at'        => CarbonImmutable::now('UTC')->addHours(2),
            ...$attributes,
        ]);
    }

    /**
     * Writes a file to the installation's disk, as media does.
     */
    protected function storeOnInstallationDisk(string $key, string $bytes): void
    {
        $this->app->make(TenantMediaDisk::class)->installation()->put($key, $bytes);
    }

    /**
     * Where a key of the installation's disk lies on this machine.
     */
    protected function installationPath(string $key): string
    {
        return $this->staging . '-disk/' . $key;
    }

    protected function installationHas(string $key): bool
    {
        return $this->app->make(TenantMediaDisk::class)->installation()->exists($key);
    }

    /**
     * The files of a zip by name, with their bytes.
     *
     * @return array<string, string>
     */
    protected function unzip(string $path): array
    {
        $zip = new ZipArchive();

        $this->assertTrue(true === $zip->open($path), 'The archive opens.');

        $files = [];

        for ($i = 0; $i < $zip->numFiles; ++$i) {
            $files[(string) $zip->getNameIndex($i)] = (string) $zip->getFromIndex($i);
        }

        $zip->close();

        return $files;
    }

    /**
     * The rows of a JSON-lines file of an unzipped archive.
     *
     * @param  array<string, string>  $files
     *
     * @return list<array<string, mixed>>
     */
    protected function jsonl(array $files, string $entity): array
    {
        $this->assertArrayHasKey("data/{$entity}.jsonl", $files);

        return array_values(array_map(
            static fn (string $line): array => json_decode($line, true, 512, JSON_THROW_ON_ERROR),
            array_filter(explode("\n", $files["data/{$entity}.jsonl"]), static fn (string $line): bool => '' !== $line),
        ));
    }
}
