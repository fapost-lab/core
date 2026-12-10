<?php

declare(strict_types=1);

namespace App\Infrastructure\DataExport\Enums;

/**
 * The codes an export's `failure` column holds besides an exception's class name. A code never carries a message.
 */
enum ExportFailure: string
{
    /** The data and media are over `data_export.max_bytes`, or the worker's disk cannot hold the archive. */
    case SizeLimit = 'size_limit';

    /** A queued or building export outlived its deadline: a worker died or the job was lost. */
    case Stalled = 'stalled';
}
