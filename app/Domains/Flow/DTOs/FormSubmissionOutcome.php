<?php

declare(strict_types=1);

namespace App\Domains\Flow\DTOs;

use App\Domains\Flow\Enums\FormSubmissionStatus;

/**
 * The answer to a form submission: its status, the submission id once accepted, the messages per field when invalid.
 */
final readonly class FormSubmissionOutcome
{
    /**
     * @param  array<string, list<string>>  $errors
     */
    private function __construct(
        public FormSubmissionStatus $status,
        public ?string $submissionId = null,
        public array $errors = [],
    ) {
    }

    public static function accepted(string $submissionId): self
    {
        return new self(FormSubmissionStatus::Accepted, $submissionId);
    }

    /**
     * @param  array<string, list<string>>  $errors
     */
    public static function invalid(array $errors): self
    {
        return new self(FormSubmissionStatus::Invalid, null, $errors);
    }

    public static function refused(FormSubmissionStatus $status): self
    {
        return new self($status);
    }
}
