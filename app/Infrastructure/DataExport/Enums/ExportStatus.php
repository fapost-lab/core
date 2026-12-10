<?php

declare(strict_types=1);

namespace App\Infrastructure\DataExport\Enums;

/**
 * Where an export is: waiting for a worker, being built, downloadable, or given up on.
 */
enum ExportStatus: string
{
    case Queued   = 'queued';
    case Building = 'building';
    case Ready    = 'ready';
    case Failed   = 'failed';

    /**
     * The statuses that count as the tenant's one active export.
     *
     * @return list<string>
     */
    public static function active(): array
    {
        return [self::Queued->value, self::Building->value, self::Ready->value];
    }
}
