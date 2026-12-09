<?php

declare(strict_types=1);

namespace App\Domains\Flow\DTOs;

use App\Domains\Flow\Enums\FormSubmissionStatus;

/**
 * The answer to a file upload for a form's file field: the handle and what the page shows of the file once stored, the
 * messages when the file is refused, or why the link itself is refused
 * ({@see \App\Domains\Flow\Services\FormUploadService}).
 */
final readonly class FormUploadOutcome
{
    /**
     * @param  array<string, list<string>>  $errors
     */
    private function __construct(
        public FormSubmissionStatus $status,
        public ?string $handle = null,
        public ?string $name = null,
        public ?int $size = null,
        public ?string $mime = null,
        public array $errors = [],
    ) {
    }

    /**
     * `Accepted` is the status of a stored upload: the file was accepted, the submission is not yet.
     */
    public static function stored(string $handle, string $name, int $size, string $mime): self
    {
        return new self(FormSubmissionStatus::Accepted, $handle, $name, $size, $mime);
    }

    /**
     * @param  array<string, list<string>>  $errors  the messages by the request's field name
     */
    public static function invalid(array $errors): self
    {
        return new self(FormSubmissionStatus::Invalid, errors: $errors);
    }

    public static function refused(FormSubmissionStatus $status): self
    {
        return new self($status);
    }
}
