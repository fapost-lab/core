<?php

declare(strict_types=1);

namespace App\Domains\Flow\DTOs;

use App\Domains\Forms\DTOs\FormLinkBinding;
use App\Domains\Forms\Models\FormVersion;

/**
 * The form version a session's marker recorded for a link, and the binding the token was verified against: the
 * version the contact is shown and answers, and what a submission needs to mark the token used
 * ({@see \App\Domains\Flow\Services\FormLinkResolver::snapshot()}).
 */
final readonly class FormLinkSnapshot
{
    public function __construct(
        public FormVersion $version,
        public FormLinkBinding $expected,
    ) {
    }
}
