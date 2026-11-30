<?php

declare(strict_types=1);

namespace App\Domains\Forms\Enums;

/**
 * Where a form link is opened, signed into its token so a link issued for one place is refused at the other.
 *
 * A Telegram Mini App link is also checked against Telegram's initData HMAC and may be opened again; a hosted-page
 * link has nothing but its token behind it, so it is single-use.
 */
enum FormLinkAudience: string
{
    case Hosted   = 'hosted';
    case Telegram = 'telegram';
}
