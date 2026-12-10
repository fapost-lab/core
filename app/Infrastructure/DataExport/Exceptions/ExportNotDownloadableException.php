<?php

declare(strict_types=1);

namespace App\Infrastructure\DataExport\Exceptions;

use RuntimeException;

/**
 * The export is not ready, has expired, or its file is gone.
 */
final class ExportNotDownloadableException extends RuntimeException
{
}
