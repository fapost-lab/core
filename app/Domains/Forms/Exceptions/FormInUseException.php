<?php

declare(strict_types=1);

namespace App\Domains\Forms\Exceptions;

use App\Domains\Forms\DTOs\FormUsage;
use RuntimeException;

/**
 * A form that a flow sends, or that a live session waits for, cannot be deleted: the flow would fail when it sends the
 * form, and the session could never receive its answers.
 */
final class FormInUseException extends RuntimeException
{
    public function __construct(
        public readonly string $formId,
        public readonly FormUsage $usage,
    ) {
        parent::__construct(sprintf(
            'Form %s is used by %d flow(s) and %d live session(s).',
            $formId,
            $usage->flows,
            $usage->sessions,
        ));
    }
}
