<?php

declare(strict_types=1);

namespace App\Infrastructure\DataExport;

use App\Domains\Media\Storage\TenantMediaDisk;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Filesystem\Filesystem;
use League\Flysystem\FilesystemException;
use RuntimeException;

/**
 * Where finished archives live: `tenants/{id}/exports/{exportId}.zip` on the installation's disk.
 *
 * Always the installation's disk and never the tenant's own (`TenantMediaDisk::resolve()`): an archive written to a
 * client's bucket would be outside the installation's reach and outlive the tenant's purge, which removes
 * `tenants/{id}/` from the installation's disk. This is also why the prefix is the one the media purge already owns.
 */
final readonly class ExportStorage
{
    public function __construct(private TenantMediaDisk $disks)
    {
    }

    /**
     * Writes the archive from a local file; returns the key.
     */
    public function put(string $tenantId, string $exportId, string $localPath): string
    {
        $key    = WorkspaceExport::objectKey($tenantId, $exportId);
        $stream = fopen($localPath, 'rb');

        if (false === $stream) {
            throw new RuntimeException('The export archive could not be read for upload.');
        }

        try {
            $this->disk()->writeStream($key, $stream, ['visibility' => 'private']);
        } finally {
            fclose($stream);
        }

        return $key;
    }

    /**
     * @return resource|null null when the object is not there
     */
    public function stream(string $key)
    {
        try {
            $stream = $this->disk()->readStream($key);
        } catch (FilesystemException) {
            return null;
        }

        return is_resource($stream) ? $stream : null;
    }

    public function delete(string $key): void
    {
        $this->disk()->delete($key);
    }

    /**
     * The archives found under a tenant's export prefix, by key, with the time each was last written.
     *
     * @return array<string, CarbonImmutable>
     */
    public function objectsOf(string $tenantId): array
    {
        $found = [];

        foreach ($this->disk()->files('tenants/' . $tenantId . '/exports') as $key) {
            $found[$key] = CarbonImmutable::createFromTimestampUTC($this->disk()->lastModified($key));
        }

        return $found;
    }

    private function disk(): Filesystem
    {
        return $this->disks->installation();
    }
}
