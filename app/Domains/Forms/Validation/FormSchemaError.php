<?php

declare(strict_types=1);

namespace App\Domains\Forms\Validation;

/**
 * Why a form schema cannot be checked, as a code: the exception keeps an English message for the log, and the console
 * translates the code for the person editing the form. The schema editor checks the same codes on the client
 * (`tests/Fixtures/forms/schema-cases.json` holds the cases both sides run).
 */
enum FormSchemaError: string
{
    case FieldsMissing        = 'fields_missing';
    case FieldNotObject       = 'field_not_object';
    case IdInvalid            = 'id_invalid';
    case IdDuplicate          = 'id_duplicate';
    case TypeUnknown          = 'type_unknown';
    case RequiredNotBool      = 'required_not_bool';
    case ValidationNotObject  = 'validation_not_object';
    case ConstraintInvalid    = 'constraint_invalid';
    case OptionsMissing       = 'options_missing';
    case OptionValueMissing   = 'option_value_missing';
    case OptionValueDuplicate = 'option_value_duplicate';
}
