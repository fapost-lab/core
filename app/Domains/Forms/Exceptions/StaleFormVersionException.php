<?php

declare(strict_types=1);

namespace App\Domains\Forms\Exceptions;

use RuntimeException;

/**
 * A save made against a version of the form that is no longer its current one: someone saved it in between. Nothing
 * of the stale save is written; the editor keeps the person's work and tells them which version is current.
 */
final class StaleFormVersionException extends RuntimeException
{
    public function __construct(public readonly int $expectedVersion, public readonly int $currentVersion)
    {
        parent::__construct(sprintf('The form is at version %d, not %d.', $currentVersion, $expectedVersion));
    }
}
