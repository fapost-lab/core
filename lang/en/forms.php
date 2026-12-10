<?php

declare(strict_types=1);

/*
| What staff read about a form's schema (App\Domains\Forms): the field types and their limits as the schema editor
| names them, and the messages of a schema the server refuses, by FormSchemaError code. Admin UI language, never
| content: what a contact reads in a form is the form's own text.
*/
return [
    // The label of the one field a new form starts with, written in the content base language; staff rename it.
    'default_field_label' => 'Question 1',
    'fields'              => [
        'name' => 'Name',
    ],
    'stale' => 'Someone saved this form meanwhile; it is now at version :version. Reload to see their changes — saving now would overwrite them.',
    'types' => [
        'text'     => 'Text',
        'number'   => 'Number',
        'email'    => 'Email',
        'phone'    => 'Phone',
        'date'     => 'Date',
        'select'   => 'Choice',
        'checkbox' => 'Checkbox',
        'file'     => 'File',
    ],
    'constraints' => [
        'min_length'   => 'Minimum length',
        'max_length'   => 'Maximum length',
        'pattern'      => 'Pattern (PCRE, with delimiters)',
        'min'          => 'Minimum',
        'max'          => 'Maximum',
        'integer_only' => 'Whole numbers only',
        'country'      => 'Default country (ISO code)',
        'max_files'    => 'Maximum files',
        'max_size_mb'  => 'Maximum file size (MB)',
        'accept'       => 'Accepted file types',
    ],
    'file_type_groups' => [
        'images'    => 'Images',
        'documents' => 'Documents',
        'audio'     => 'Audio',
        'video'     => 'Video',
    ],
    'schema_errors' => [
        'fields_missing'         => 'Add at least one field.',
        'field_not_object'       => 'This field cannot be read.',
        'id_invalid'             => 'This field has an invalid key.',
        'id_duplicate'           => 'Two fields share one key.',
        'type_unknown'           => 'Unknown field type.',
        'required_not_bool'      => '"Required" must be on or off.',
        'validation_not_object'  => 'The limits of this field cannot be read.',
        'constraint_invalid'     => 'This limit has an invalid value.',
        'options_missing'        => 'Add at least one option.',
        'option_value_missing'   => 'An option has no value.',
        'option_value_duplicate' => 'Two options share one value.',
    ],
    'text_errors' => [
        'not_localized' => 'The text must be given per language.',
        'too_long'      => 'At most :max characters.',
        'base_required' => 'Fill in the text in the base language (:language).',
    ],
];
