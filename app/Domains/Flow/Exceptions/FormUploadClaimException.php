<?php

declare(strict_types=1);

namespace App\Domains\Flow\Exceptions;

use RuntimeException;

/**
 * A submission names an upload that is not its link's to claim, found out inside the submission's transaction: thrown
 * to roll the transaction back, the link's mark of use with it, so the link is not burned
 * ({@see \App\Domains\Flow\Services\FormSubmissionService}).
 */
final class FormUploadClaimException extends RuntimeException
{
    /**
     * @param  array<string, list<string>>  $errors  the messages by field id
     */
    public function __construct(public readonly array $errors)
    {
        parent::__construct('A submission names an upload that is not its link\'s.');
    }
}
