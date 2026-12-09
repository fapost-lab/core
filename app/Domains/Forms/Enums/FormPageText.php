<?php

declare(strict_types=1);

namespace App\Domains\Forms\Enums;

/**
 * Every text of the hosted form page that is not the form's own, by the system translation key it is read under
 * (`forms.page.*`). The page speaks to a contact, so these are content like the validation messages
 * ({@see \App\Domains\Forms\Validation\FormValidationMessage}): the runtime registers each key with defaults in en, ru
 * and uk, and a tenant or an assistant overrides them on the Translations screen.
 *
 * The Telegram Mini App reads the same texts (`forbidden_*` and `incomplete_*` are its own: someone else opened the
 * form, the link carries no token), so neither screen has a word of its own in a language.
 *
 * A case is never renamed: a tenant's override is stored under its key.
 */
enum FormPageText: string
{
    case Title             = 'forms.page.title';
    case Submit            = 'forms.page.submit';
    case Sending           = 'forms.page.sending';
    case SelectPlaceholder = 'forms.page.select_placeholder';
    case RequiredMissing   = 'forms.page.required_missing';
    case FixAnswers        = 'forms.page.fix_answers';
    case Busy              = 'forms.page.busy';
    case Error             = 'forms.page.error';
    case Throttled         = 'forms.page.throttled';
    case SubmittedTitle    = 'forms.page.submitted_title';
    case SubmittedBody     = 'forms.page.submitted_body';
    case ClosedTitle       = 'forms.page.closed_title';
    case ClosedBody        = 'forms.page.closed_body';
    case ExpiredTitle      = 'forms.page.expired_title';
    case ExpiredBody       = 'forms.page.expired_body';
    case NotFoundTitle     = 'forms.page.not_found_title';
    case NotFoundBody      = 'forms.page.not_found_body';
    case ForbiddenTitle    = 'forms.page.forbidden_title';
    case ForbiddenBody     = 'forms.page.forbidden_body';
    case IncompleteTitle   = 'forms.page.incomplete_title';
    case IncompleteBody    = 'forms.page.incomplete_body';
    case UploadChoose      = 'forms.page.upload_choose';
    case UploadRemove      = 'forms.page.upload_remove';
    case UploadInProgress  = 'forms.page.upload_in_progress';
    case UploadFailed      = 'forms.page.upload_failed';
    case UploadTooLarge    = 'forms.page.upload_too_large';
    case UploadTooMany     = 'forms.page.upload_too_many';

    /**
     * The key the page's script reads the text under: the case's name in snake case, which is what the key ends with.
     */
    public function slot(): string
    {
        return mb_substr($this->value, mb_strlen('forms.page.'));
    }
}
