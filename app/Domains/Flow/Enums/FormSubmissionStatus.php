<?php

declare(strict_types=1);

namespace App\Domains\Flow\Enums;

/**
 * What became of a form submission ({@see \App\Domains\Flow\Services\FormSubmissionService}).
 */
enum FormSubmissionStatus: string
{
    /** Recorded and its run continues; also every repeat of a submission already accepted for the same link. */
    case Accepted = 'accepted';

    /** The answers failed the form's schema; nothing was written and the link is still usable. */
    case Invalid = 'invalid';

    /** The link is not a link of this tenant's session, or does not match it. Nothing more is said. */
    case NotFound = 'not_found';

    /** The link's lifetime is over. */
    case Expired = 'expired';

    /** The session no longer waits for this form (timed out, reset, moved on). */
    case Closed = 'closed';

    /** The person who opened the Mini App is not the session's contact. */
    case Forbidden = 'forbidden';

    /** The session was changed by another worker at the same moment; the same submission may be sent again. */
    case Busy = 'busy';
}
