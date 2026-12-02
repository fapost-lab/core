<?php

declare(strict_types=1);

namespace App\Domains\Flow\Translations;

use App\Domains\Flow\Contracts\ContentTranslatorInterface;
use App\Domains\Forms\Contracts\FormTextsInterface;
use App\Domains\Tenancy\Settings\TenantSettings;

/**
 * Gives a form's texts in a contact's language: the runtime's side of the Forms port {@see FormTextsInterface}, for the `form`
 * node, the submission path and the pages that show a form.
 *
 * The language is the caller's — what it resolved for the contact through `LanguageResolverInterface` or what the
 * session holds; nothing here picks one. The tenant's content base language is read on each call, never kept.
 */
final readonly class FormTextTranslator
{
    public function __construct(
        private ContentTranslatorInterface $translator,
        private TenantSettings $tenantSettings,
    ) {
    }

    public function forLanguage(string $language): FormTextsInterface
    {
        return new TranslatedFormTexts($this->translator, $language, $this->tenantSettings->content_base_language);
    }
}
