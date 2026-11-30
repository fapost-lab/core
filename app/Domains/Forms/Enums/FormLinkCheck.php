<?php

declare(strict_types=1);

namespace App\Domains\Forms\Enums;

/**
 * The outcome of checking a form link token.
 */
enum FormLinkCheck: string
{
    /** Signed by this application, not expired, for the expected audience and binding. */
    case Valid = 'valid';

    /** Not a token, or its signature does not verify: malformed, forged or tampered with. */
    case Invalid = 'invalid';

    /** Signed by this application, but its lifetime is over. */
    case Expired = 'expired';

    /** Signed by this application, but for another audience, tenant, session, node or form version. */
    case Mismatch = 'mismatch';

    /** A single-use token that was already used. */
    case Used = 'used';
}
