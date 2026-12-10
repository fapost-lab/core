<?php

declare(strict_types=1);

namespace App\Infrastructure\DataExport;

/**
 * A finished archive on the worker's disk, not yet uploaded.
 */
final readonly class BuiltArchive
{
    /**
     * @param  array<string, mixed>  $counts  rows per entity and what became of the media files
     */
    public function __construct(
        public string $zipPath,
        public int $bytes,
        public array $counts,
    ) {
    }
}
