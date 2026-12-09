<?php

declare(strict_types=1);

namespace App\Domains\Flow\DTOs;

use App\Domains\Assistant\Models\Assistant;
use App\Domains\Contact\Models\Contact;
use App\Domains\Flow\Models\FlowSession;
use App\Domains\Forms\DTOs\FormLinkClaims;

/**
 * What a form link names once it has been read and the person opening it checked: the token's claims, and the session,
 * contact and assistant they point at ({@see \App\Domains\Flow\Services\FormLinkResolver::resolve()}).
 */
final readonly class FormLinkContext
{
    public function __construct(
        public FormLinkClaims $claims,
        public FlowSession $session,
        public Contact $contact,
        public Assistant $assistant,
    ) {
    }
}
