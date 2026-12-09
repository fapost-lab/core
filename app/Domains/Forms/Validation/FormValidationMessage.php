<?php

declare(strict_types=1);

namespace App\Domains\Forms\Validation;

/**
 * Every message the server's check of an answer can give a contact, by the system translation key it is read under
 * (`forms.validation.*`). The runtime registers each key with its default texts, and a tenant or an assistant may
 * override them on the Translations screen like any other system text.
 *
 * A case is never renamed: a tenant's override is stored under its key.
 */
enum FormValidationMessage: string
{
    case Required      = 'forms.validation.required';
    case Accepted      = 'forms.validation.accepted';
    case Invalid       = 'forms.validation.invalid';
    case TextMinLength = 'forms.validation.text_min_length';
    case TextMaxLength = 'forms.validation.text_max_length';
    case Pattern       = 'forms.validation.pattern';
    case Number        = 'forms.validation.number';
    case Integer       = 'forms.validation.integer';
    case NumberMin     = 'forms.validation.number_min';
    case NumberMax     = 'forms.validation.number_max';
    case Email         = 'forms.validation.email';
    case Phone         = 'forms.validation.phone';
    case Date          = 'forms.validation.date';
    case Option        = 'forms.validation.option';
    case FileType      = 'forms.validation.file_type';
    case FileTooLarge  = 'forms.validation.file_too_large';
    case FileTooMany   = 'forms.validation.file_too_many';
    case FileNotFound  = 'forms.validation.file_not_found';
}
