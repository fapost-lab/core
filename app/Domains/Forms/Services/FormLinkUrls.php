<?php

declare(strict_types=1);

namespace App\Domains\Forms\Services;

use App\Domains\Tenancy\Contracts\TenantContextInterface;
use App\Domains\Tenancy\Support\TenantHost;

/**
 * The URLs a form link opens, on the current tenant's host: the Telegram Mini App's form page and the hosted form page
 * for every other channel. The token travels in the URL; it is the link's only credential on the hosted page.
 *
 * The hosted path `f/{token}` is served by the hosted form page (`HostedFormPageController`); it answers a link that is
 * used, expired or not the tenant's with a page that says so.
 */
final readonly class FormLinkUrls
{
    /** The hosted page's path prefix; the token is the next segment. */
    public const string HOSTED_PATH = 'f';

    /** The Mini App's form route (`resources/js/tma/router.ts`); the form id is the next segment. */
    public const string MINI_APP_PATH = 'tma/form';

    /** What a masked hosted link's token reads as. */
    public const string MASKED_TOKEN = '…';

    /** A hosted link's path with its token (`v1.<claims>.<signature>`, base64url parts), as it appears in a text. */
    private const string HOSTED_LINK_PATTERN = '#/' . self::HOSTED_PATH . '/v1\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+#';

    public function __construct(
        private TenantContextInterface $tenants,
    ) {
    }

    /**
     * The text with the token of every hosted link in it masked, for a copy that is kept (the transcript): the token is
     * the hosted page's only credential, and whoever reads it could open and submit the contact's form.
     */
    public static function redact(string $text): string
    {
        return preg_replace(self::HOSTED_LINK_PATTERN, '/' . self::HOSTED_PATH . '/' . self::MASKED_TOKEN, $text) ?? $text;
    }

    /**
     * Whether the tenant's links are `https`, the only kind a messenger opens as a web app.
     */
    public function isSecure(): bool
    {
        return str_starts_with(TenantHost::urlFor($this->tenants->get(), ''), 'https://');
    }

    public function miniApp(string $formId, string $token): string
    {
        return TenantHost::urlFor(
            $this->tenants->get(),
            self::MINI_APP_PATH . '/' . rawurlencode($formId) . '?' . http_build_query(['token' => $token]),
        );
    }

    public function hosted(string $token): string
    {
        return TenantHost::urlFor($this->tenants->get(), self::HOSTED_PATH . '/' . rawurlencode($token));
    }
}
