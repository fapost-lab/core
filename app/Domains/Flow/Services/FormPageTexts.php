<?php

declare(strict_types=1);

namespace App\Domains\Flow\Services;

use App\Domains\Flow\Contracts\ContentTranslatorInterface;
use App\Domains\Forms\Enums\FormPageText;
use App\Domains\Tenancy\Settings\TenantSettings;

/**
 * The texts of the screens a contact fills a form in on, the hosted page and the Telegram Mini App, in their language:
 * the system translations of {@see FormPageText}, read through the content translator chain so an assistant's or the
 * tenant's override wins over the catalog's default. Neither screen has a word of its own; both take this map by slot.
 *
 * The language is the contact's when the link was read back to a session; a link that names none has no contact, so it
 * is the tenant's content base language, read on each call.
 */
final readonly class FormPageTexts
{
    public function __construct(
        private ContentTranslatorInterface $translator,
        private TenantSettings $tenantSettings,
    ) {
    }

    /**
     * @param  string|null  $contactLanguage  the contact's language; null when the link names no contact
     */
    public function language(?string $contactLanguage): string
    {
        return $contactLanguage ?? $this->tenantSettings->content_base_language;
    }

    /**
     * @param  list<FormPageText>|null  $wanted  the texts to read; every one when null
     * @return array<string, string> the texts by slot ({@see FormPageText::slot()})
     */
    public function forLanguage(string $language, ?array $wanted = null): array
    {
        $texts = [];

        foreach ($wanted ?? FormPageText::cases() as $text) {
            $texts[$text->slot()] = $this->translator->translate($text->value, $language);
        }

        return $texts;
    }
}
