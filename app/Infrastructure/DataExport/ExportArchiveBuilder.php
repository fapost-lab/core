<?php

declare(strict_types=1);

namespace App\Infrastructure\DataExport;

use App\Domains\Forms\Services\FormAnswersExporter;
use App\Domains\Media\Storage\TenantMediaDisk;
use App\Domains\Tenancy\Contracts\TenantInterface;
use App\Infrastructure\DataExport\Exceptions\ExportTooLargeException;
use App\Infrastructure\DataExport\Sections\ExportSectionInterface;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use League\Flysystem\FilesystemException;
use RuntimeException;
use ZipArchive;

/**
 * Builds one workspace's archive on this worker's disk: `data/<entity>.jsonl` for every section of the catalog,
 * `data/contacts.csv`, the media files, and `manifest.json`, zipped.
 *
 * Everything is staged in a directory of its own under `data_export.tmp_path` before the zip is closed: ZipArchive
 * reads the files it was given only on `close()`, and a stored file may be deleted by a cleanup or an erasure while the
 * export runs, so a media file is copied at the moment it is reached, from the installation's disk and also when that
 * disk is local. A file that is gone by then is listed in the manifest as missing, not an error. Media are stored
 * without compression (they are mostly compressed already); the data files are deflated.
 *
 * What is not a copy: a file the tenant keeps in its own storage (`storage_disk = tenant`) is listed in the manifest
 * with its location and never read. Before anything is copied the media's size is checked against the ceiling
 * (`data_export.max_bytes`) and the free disk (twice the media plus a margin); the running total, in bytes, is checked
 * against the ceiling as data and media are written, and the free disk again before zipping (everything staged, data
 * files included, plus the margin). Over either, {@see ExportTooLargeException}.
 *
 * Not a snapshot: it reads batch after batch with no long transaction, so the manifest says the data was collected
 * between `started_at` and `finished_at`. Never writes to the database.
 */
final class ExportArchiveBuilder
{
    public const int FORMAT_VERSION = 1;

    private const int JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE;

    private int $written = 0;

    public function __construct(
        private readonly ExportCatalog $catalog,
        private readonly TenantMediaDisk $disks,
        private readonly ConnectionResolverInterface $database,
    ) {
    }

    /**
     * Where one export is staged on this worker.
     */
    public static function workingDirectory(string $exportId): string
    {
        return mb_rtrim((string) config('data_export.tmp_path'), '/') . '/' . $exportId;
    }

    /**
     * A name that is safe as a path inside the archive: ASCII letters, digits, dot, dash and underscore.
     */
    public static function safeName(string $name): string
    {
        $safe = mb_trim((string) preg_replace('/[^A-Za-z0-9._-]+/', '_', Str::ascii(basename(str_replace('\\', '/', $name)))), '._');

        return '' === $safe ? 'file' : mb_substr($safe, 0, 100);
    }

    public function build(TenantInterface $tenant, string $exportId, CarbonImmutable $startedAt): BuiltArchive
    {
        $this->written = 0;

        $dir   = self::workingDirectory($exportId);
        $chunk = max(1, (int) config('data_export.chunk', 1000));

        File::ensureDirectoryExists($dir . '/data', 0700);
        File::ensureDirectoryExists($dir . '/media', 0700);

        $this->assertFits($dir);

        /** @var list<array{path: string, entity: string, rows: int, bytes: int}> $files */
        $files  = [];
        $counts = ['entities' => [], 'media' => ['copied' => 0, 'in_own_storage' => 0, 'missing' => 0]];

        $contacts = null;

        foreach ($this->catalog->sections() as $section) {
            $files[] = $this->writeSection($section, $dir, $chunk);

            $counts['entities'][$section->entity()] = $files[array_key_last($files)]['rows'];

            if ('contacts' === $section->entity()) {
                $contacts = $section;
            }
        }

        if (null !== $contacts) {
            $csv = $this->writeContactsCsv($contacts, $dir, $chunk);

            $files[] = ['path' => 'data/contacts.csv', 'entity' => 'contacts.csv', 'rows' => $csv['rows'], 'bytes' => $csv['bytes']];
        }

        $media = $this->stageMedia($dir, $chunk);

        $counts['media'] = ['copied' => count($media['copied']), 'in_own_storage' => count($media['in_own_storage']), 'missing' => count($media['missing'])];

        $manifest = $this->manifest($tenant, $startedAt, $files, $media);

        file_put_contents($dir . '/manifest.json', json_encode($manifest, self::JSON_FLAGS | JSON_PRETTY_PRINT));

        $zipPath = $dir . '/archive.zip';

        $this->assertRoomForZip($dir);
        $this->zip($zipPath, $dir, $files, $media['copied']);

        return new BuiltArchive($zipPath, (int) filesize($zipPath), $counts);
    }

    /**
     * Fails before any copy when the media cannot fit the ceiling or the worker's free disk.
     */
    private function assertFits(string $dir): void
    {
        $mediaBytes = $this->mediaBytes();

        if ($mediaBytes > (int) config('data_export.max_bytes')) {
            throw ExportTooLargeException::overCeiling();
        }

        $free = @disk_free_space($dir);

        if (false !== $free && $free < 2 * $mediaBytes + (int) config('data_export.free_margin_bytes', 0)) {
            throw ExportTooLargeException::noFreeSpace();
        }
    }

    /**
     * Before zipping: the archive takes up to what was staged again, data files included, so the free disk must hold
     * that plus the margin.
     */
    private function assertRoomForZip(string $dir): void
    {
        $free = @disk_free_space($dir);

        if (false !== $free && $free < $this->written + (int) config('data_export.free_margin_bytes', 0)) {
            throw ExportTooLargeException::noFreeSpace();
        }
    }

    /**
     * The bytes of the files that will be copied: those in the installation's storage, not in the trash.
     */
    private function mediaBytes(): int
    {
        return (int) $this->database->connection()->table('media_files as f')
            ->join('media_blobs as b', 'b.id', '=', 'f.blob_id')
            ->whereNull('f.deleted_at')
            ->where('b.storage_disk', '<>', TenantMediaDisk::TENANT_DISK)
            ->sum('b.size');
    }

    /**
     * @return array{path: string, entity: string, rows: int, bytes: int}
     */
    private function writeSection(ExportSectionInterface $section, string $dir, int $chunk): array
    {
        $relative = 'data/' . $section->entity() . '.jsonl';
        $handle   = $this->open($dir . '/' . $relative);
        $rows     = 0;

        try {
            foreach ($section->batches($chunk) as $batch) {
                foreach ($batch as $row) {
                    $line = json_encode($row, self::JSON_FLAGS) . "\n";

                    $this->track(mb_strlen($line, '8bit'));
                    fwrite($handle, $line);

                    ++$rows;
                }
            }
        } finally {
            fclose($handle);
        }

        return ['path' => $relative, 'entity' => $section->entity(), 'rows' => $rows, 'bytes' => (int) filesize($dir . '/' . $relative)];
    }

    /**
     * The contacts as a spreadsheet: one row each, their groups and tags joined with `;`. Cells that a spreadsheet
     * would read as a formula are escaped.
     *
     * @return array{rows: int, bytes: int}
     */
    private function writeContactsCsv(ExportSectionInterface $contacts, string $dir, int $chunk): array
    {
        $path   = $dir . '/data/contacts.csv';
        $handle = $this->open($path);
        $rows   = 0;

        fwrite($handle, "\u{FEFF}");
        $this->put($handle, ['id', 'platform', 'external_id', 'language', 'is_authenticated', 'groups', 'tags', 'meta', 'attributes', 'created_at', 'updated_at']);

        try {
            foreach ($contacts->batches($chunk) as $batch) {
                $ids    = array_map(static fn (array $row): string => (string) $row['id'], $batch);
                $groups = $this->joined('contact_group_members as m', 'contact_groups as g', 'g.id', 'm.contact_group_id', 'm.contact_id', 'g.name', $ids);
                $tags   = $this->joined('contact_tags as t', null, null, null, 't.contact_id', 't.tag', $ids);

                foreach ($batch as $row) {
                    $id = (string) $row['id'];

                    $this->put($handle, [
                        $id,
                        $row['platform'],
                        $row['external_id'],
                        $row['language'],
                        true === $row['is_authenticated'] ? 'true' : 'false',
                        implode(';', $groups[$id] ?? []),
                        implode(';', $tags[$id] ?? []),
                        null === $row['meta'] ? '' : json_encode($row['meta'], self::JSON_FLAGS),
                        null === $row['attributes'] ? '' : json_encode($row['attributes'], self::JSON_FLAGS),
                        $row['created_at'],
                        $row['updated_at'],
                    ]);

                    ++$rows;
                }
            }
        } finally {
            fclose($handle);
        }

        clearstatcache(true, $path);

        return ['rows' => $rows, 'bytes' => (int) filesize($path)];
    }

    /**
     * The values of a column per contact: `table` alone (`contact_tags`) or joined through a second table.
     *
     * @param  list<string>  $ids
     *
     * @return array<string, list<string>>
     */
    private function joined(string $table, ?string $joinTable, ?string $joinLeft, ?string $joinRight, string $ownerColumn, string $valueColumn, array $ids): array
    {
        $query = $this->database->connection()->table($table);

        if (null !== $joinTable) {
            $query->join($joinTable, $joinLeft, '=', $joinRight);
        }

        $found = [];

        foreach ($query->whereIn($ownerColumn, $ids)->orderBy($valueColumn)->get([$ownerColumn . ' as owner', $valueColumn . ' as value']) as $row) {
            $found[(string) $row->owner][] = (string) $row->value;
        }

        return $found;
    }

    /**
     * @param  resource  $handle
     * @param  list<mixed>  $cells
     */
    private function put($handle, array $cells): void
    {
        $line = fopen('php://memory', 'w+');

        fputcsv(
            $line,
            array_map(static fn (mixed $cell): string => FormAnswersExporter::safeCell(is_scalar($cell) ? (string) $cell : ''), $cells),
            ',',
            '"',
            '',
        );
        rewind($line);

        $text = (string) stream_get_contents($line);

        fclose($line);
        $this->track(mb_strlen($text, '8bit'));
        fwrite($handle, $text);
    }

    /**
     * Copies the files of the installation's storage into the staging directory, and lists the rest.
     *
     * @return array{copied: list<array{file_id: string, name: string, path: string, bytes: int}>, in_own_storage: list<array{file_id: string, name: string, storage_path: string, bytes: int|null}>, missing: list<array{file_id: string, name: string, reason: string}>}
     */
    private function stageMedia(string $dir, int $chunk): array
    {
        $disk  = $this->disks->installation();
        $media = ['copied' => [], 'in_own_storage' => [], 'missing' => []];
        $after = null;

        do {
            $query = $this->database->connection()->table('media_files as f')
                ->leftJoin('media_blobs as b', 'b.id', '=', 'f.blob_id')
                ->whereNull('f.deleted_at')
                ->orderBy('f.id')
                ->limit($chunk);

            if (null !== $after) {
                $query->where('f.id', '>', $after);
            }

            $rows = $query->get(['f.id as id', 'f.name as name', 'b.storage_disk as storage_disk', 'b.storage_path as storage_path', 'b.size as size']);

            foreach ($rows as $row) {
                $id   = (string) $row->id;
                $name = (string) $row->name;

                if (null === $row->storage_path) {
                    $media['missing'][] = ['file_id' => $id, 'name' => $name, 'reason' => 'no stored object'];

                    continue;
                }

                if (TenantMediaDisk::TENANT_DISK === $row->storage_disk) {
                    $media['in_own_storage'][] = ['file_id' => $id, 'name' => $name, 'storage_path' => (string) $row->storage_path, 'bytes' => null === $row->size ? null : (int) $row->size];

                    continue;
                }

                $this->assertCeiling((int) $row->size);

                $path   = 'media/' . $id . '-' . self::safeName($name);
                $copied = $this->copy($this->readOrNull($disk, (string) $row->storage_path), $dir . '/' . $path);

                if (null === $copied) {
                    $media['missing'][] = ['file_id' => $id, 'name' => $name, 'reason' => 'object not found in storage'];

                    continue;
                }

                $this->track($copied);
                $media['copied'][] = ['file_id' => $id, 'name' => $name, 'path' => $path, 'bytes' => $copied];
            }

            $after = $rows->isEmpty() ? null : (string) $rows->last()->id;
        } while ($rows->count() === $chunk);

        return $media;
    }

    private function assertCeiling(int $incoming): void
    {
        if ($this->written + $incoming > (int) config('data_export.max_bytes')) {
            throw ExportTooLargeException::overCeiling();
        }
    }

    private function track(int $bytes): void
    {
        $this->written += $bytes;

        $this->assertCeiling(0);
    }

    /**
     * @return resource|null null when the object is not in the storage
     */
    private function readOrNull(Filesystem $disk, string $path)
    {
        try {
            $stream = $disk->readStream($path);
        } catch (FilesystemException) {
            return null;
        }

        return is_resource($stream) ? $stream : null;
    }

    /**
     * @param  resource|null  $source
     *
     * @return int|null the bytes copied, null when the object is not there
     */
    private function copy($source, string $target): ?int
    {
        if (null === $source) {
            return null;
        }

        $out = $this->open($target);

        try {
            $bytes = stream_copy_to_stream($source, $out);
        } finally {
            fclose($source);
            fclose($out);
        }

        if (false === $bytes) {
            @unlink($target);

            return null;
        }

        return $bytes;
    }

    /**
     * @return resource
     */
    private function open(string $path)
    {
        $handle = fopen($path, 'wb');

        if (false === $handle) {
            throw new RuntimeException('The export staging file could not be opened.');
        }

        return $handle;
    }

    /**
     * @param  list<array{path: string, entity: string, rows: int, bytes: int}>  $files
     * @param  array{copied: list<array{file_id: string, name: string, path: string, bytes: int}>, in_own_storage: list<array<string, mixed>>, missing: list<array<string, mixed>>}  $media
     *
     * @return array<string, mixed>
     */
    private function manifest(TenantInterface $tenant, CarbonImmutable $startedAt, array $files, array $media): array
    {
        $now = CarbonImmutable::now('UTC');

        return [
            'format_version' => self::FORMAT_VERSION,
            'generated_at'   => $now->toIso8601ZuluString(),
            'started_at'     => $startedAt->utc()->toIso8601ZuluString(),
            'finished_at'    => $now->toIso8601ZuluString(),
            'tenant'         => ['id' => $tenant->getId(), 'slug' => $tenant->getSlug()],
            'files'          => $files,
            'media'          => [
                'copied'         => $media['copied'],
                'in_own_storage' => $media['in_own_storage'],
                'missing'        => $media['missing'],
            ],
            'excluded'     => $this->catalog->excludedEntries(),
            'not_included' => $this->catalog->notIncluded(),
            'note'         => 'Not a point-in-time snapshot: the data was read between started_at and finished_at while the workspace kept working.',
        ];
    }

    /**
     * @param  list<array{path: string, entity: string, rows: int, bytes: int}>  $files
     * @param  list<array{file_id: string, name: string, path: string, bytes: int}>  $copied
     */
    private function zip(string $zipPath, string $dir, array $files, array $copied): void
    {
        $zip = new ZipArchive();

        if (true !== $zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE)) {
            throw new RuntimeException('The export archive could not be created.');
        }

        $zip->addFile($dir . '/manifest.json', 'manifest.json');

        foreach ($files as $file) {
            $zip->addFile($dir . '/' . $file['path'], $file['path']);
        }

        foreach ($copied as $file) {
            $zip->addFile($dir . '/' . $file['path'], $file['path']);
            $zip->setCompressionName($file['path'], ZipArchive::CM_STORE);
        }

        if (true !== $zip->close()) {
            throw new RuntimeException('The export archive could not be written.');
        }
    }
}
