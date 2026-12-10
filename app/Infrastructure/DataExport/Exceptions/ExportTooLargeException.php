<?php

declare(strict_types=1);

namespace App\Infrastructure\DataExport\Exceptions;

use RuntimeException;

/**
 * The workspace does not fit one export: over the configured ceiling, or more than the worker's free disk can stage.
 */
final class ExportTooLargeException extends RuntimeException
{
    public static function overCeiling(): self
    {
        return new self('The workspace is over the export size ceiling.');
    }

    public static function noFreeSpace(): self
    {
        return new self('The worker has too little free disk to stage the export.');
    }
}
