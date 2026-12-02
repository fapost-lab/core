<?php

declare(strict_types=1);

namespace App\Domains\Flow\Translations;

use App\Domains\Flow\Contracts\ContentTranslatorInterface;
use App\Domains\Forms\Contracts\FormTextsInterface;
use App\Domains\Forms\Validation\FormText;
use App\Domains\Forms\Validation\FormValidationMessage;

/**
 * A form's texts in one contact language, made by {@see FormTextTranslator}.
 *
 * An author's text is picked as the renderer picks it ({@see FormText::in()}: the language, the tenant's base language,
 * then the first non-empty text by language code); not through `ContentTranslatorInterface::resolveField()`, which
 * would return a blank translation as it is and take the first key in an order `jsonb` does not keep. A validation
 * message is a system translation, read through the content translator chain: an assistant's or the tenant's override,
 * then the catalog's default ({@see FormsSystemTranslations}).
 */
final readonly class TranslatedFormTexts implements FormTextsInterface
{
    public function __construct(
        private ContentTranslatorInterface $translator,
        private string $language,
        private string $baseLanguage,
    ) {
    }

    public function text(string|array|null $text): string
    {
        return FormText::in($text, $this->language, $this->baseLanguage);
    }

    public function message(FormValidationMessage $message): string
    {
        return $this->translator->translate($message->value, $this->language);
    }
}
