<?php

declare(strict_types=1);

namespace App\Domains\Flow\DTOs;

use App\Domains\Flow\Enums\FormSubmissionStatus;

/**
 * The answer to opening a form link: the form as the contact sees it (its id, their language and the fields with every
 * text in that language), or the status that refused it. The status is one of {@see FormSubmissionStatus}, as for a
 * submission, so the pages that open and submit a form answer a refusal the same way.
 *
 * A refusal carries the contact's language once the link was read back to a session (a form already answered, a
 * version gone, a link that expired); a link that names no session of this tenant has no contact to speak to, so it carries none.
 */
final readonly class FormDisplayOutcome
{
    /**
     * @param  list<array<array-key, mixed>>  $fields
     */
    private function __construct(
        public ?FormSubmissionStatus $refusal,
        public ?string $formId = null,
        public ?string $language = null,
        public array $fields = [],
    ) {
    }

    /**
     * @param  list<array<array-key, mixed>>  $fields
     */
    public static function shown(string $formId, string $language, array $fields): self
    {
        return new self(null, $formId, $language, $fields);
    }

    public static function refused(FormSubmissionStatus $status, ?string $language = null): self
    {
        return new self($status, null, $language);
    }
}
