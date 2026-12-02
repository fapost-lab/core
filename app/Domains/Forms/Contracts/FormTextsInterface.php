<?php

declare(strict_types=1);

namespace App\Domains\Forms\Contracts;

use App\Domains\Forms\Validation\FormValidationMessage;

/**
 * The texts of a form in the one language a contact reads it in: an author's text (`label`, `placeholder`, an option's
 * `label`) picked for that language, and the server's validation messages in it.
 *
 * Forms owns the port and the runtime implements it over the content translator chain (Forms does not depend on Flow):
 * whoever shows a form to a contact or checks the contact's answers passes the language it resolved for them.
 */
interface FormTextsInterface
{
    /**
     * An author's text in the contact's language: a string as given, a map of language code to text by its language
     * ({@see \App\Domains\Forms\Validation\FormText::in()}); an empty string when it has none.
     *
     * @param  string|array<array-key, mixed>|null  $text
     */
    public function text(string|array|null $text): string;

    /**
     * The template of a validation message in the contact's language. It may hold `:attribute` (the field's label in
     * that language) and, for a limit, `:min` or `:max`.
     */
    public function message(FormValidationMessage $message): string;
}
