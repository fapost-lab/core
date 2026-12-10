<?php

declare(strict_types=1);

namespace App\Domains\Flow\DTOs;

/**
 * What the hosted form page answers to an opened link: the HTTP status, the language its texts are in, those texts by
 * slot ({@see \App\Domains\Forms\Enums\FormPageText::slot()}), and — when the form is shown — its id, fields and the MIME types each file field takes. A
 * page that refuses the link has no form, only the title and the body that say why.
 */
final readonly class HostedFormPageData
{
    /**
     * @param  array<string, string>  $texts
     * @param  list<array<array-key, mixed>>  $fields
     * @param  array<string, list<string>>  $accept  the MIME types each file field takes, by field id
     */
    public function __construct(
        public int $status,
        public string $language,
        public array $texts,
        public ?string $formId = null,
        public array $fields = [],
        public array $accept = [],
        public ?string $heading = null,
        public ?string $body = null,
    ) {
    }

    public function isForm(): bool
    {
        return null !== $this->formId;
    }
}
