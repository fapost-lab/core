<?php

declare(strict_types=1);

namespace App\Domains\Forms\Validation;

/**
 * The kinds of field a form schema may hold, and so the kinds of answer the server checks.
 *
 * `text`, `select` and `checkbox` are the mini app renderer's own; `number`, `email`, `phone` and `date` are the textual
 * kinds an `input` node already accepts, carried over by name (Forms does not depend on Flow, so the enum is not
 * shared). File, contact and location answers are not form fields yet: files come through the media pipeline later.
 */
enum FormFieldType: string
{
    case Text     = 'text';
    case Number   = 'number';
    case Email    = 'email';
    case Phone    = 'phone';
    case Date     = 'date';
    case Select   = 'select';
    case Checkbox = 'checkbox';
}
