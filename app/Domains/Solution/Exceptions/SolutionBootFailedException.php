<?php

declare(strict_types=1);

namespace App\Domains\Solution\Exceptions;

use App\Domains\Solution\DTO\SolutionBootFailure;
use RuntimeException;

/**
 * Reported when an installed Solution's provider threw while the process booted. The Solution is degraded in that
 * process and the rest of the installation keeps running; the provider's own exception is the previous one.
 */
final class SolutionBootFailedException extends RuntimeException
{
    public static function from(SolutionBootFailure $failure): self
    {
        return new self(
            sprintf('Solution "%s" failed to boot (%s): %s: %s', $failure->solutionId, $failure->phase->value, $failure->exceptionClass, $failure->message),
            0,
            $failure->exception,
        );
    }
}
