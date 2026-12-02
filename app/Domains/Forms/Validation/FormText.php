<?php

declare(strict_types=1);

namespace App\Domains\Forms\Validation;

/**
 * Picks one language's text out of a form text: a string, or a map of language code to text, as flow content is.
 *
 * The order is the renderer's (`textIn()` in `resources/js/shared/forms/localized.ts`): the language's own text, else
 * the base language's, else the first non-empty one by language code — sorted, because a `jsonb` column does not keep
 * the order of keys. A blank text counts as missing, so an untranslated language falls through instead of showing
 * nothing.
 */
final class FormText
{
    /**
     * @return string the text; an empty string when there is none
     */
    public static function in(mixed $text, ?string $language, ?string $baseLanguage): string
    {
        if (is_string($text)) {
            return $text;
        }

        if (!is_array($text)) {
            return '';
        }

        foreach ([$language, $baseLanguage] as $code) {
            if (null !== $code && self::isText($text[$code] ?? null)) {
                return $text[$code];
            }
        }

        ksort($text, SORT_STRING);

        foreach ($text as $candidate) {
            if (self::isText($candidate)) {
                return $candidate;
            }
        }

        return '';
    }

    /**
     * @phpstan-assert-if-true string $candidate
     */
    private static function isText(mixed $candidate): bool
    {
        return is_string($candidate) && '' !== mb_trim($candidate);
    }
}
