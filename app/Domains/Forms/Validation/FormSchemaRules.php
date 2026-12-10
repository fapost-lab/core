<?php

declare(strict_types=1);

namespace App\Domains\Forms\Validation;

use App\Domains\Forms\Contracts\FormTextsInterface;

/**
 * A form schema turned into Laravel validation rules: one rule list per field, keyed by the field id, the contact's
 * message for each rule, and the field labels in the contact's language as the attribute names those messages use.
 *
 * The schema is `{fields: [field, ...]}`, each field as {@see FormField} reads it — the shape the mini app renderer
 * already draws. A schema that cannot be checked throws {@see InvalidFormSchemaException} instead of yielding rules
 * that would let answers through.
 */
final readonly class FormSchemaRules
{
    /**
     * @param  list<FormField>  $fields
     */
    private function __construct(public array $fields)
    {
    }

    /**
     * @param  array<array-key, mixed>  $schema
     *
     * @throws InvalidFormSchemaException
     */
    public static function fromSchema(array $schema): self
    {
        $fields = $schema['fields'] ?? null;

        if (!is_array($fields) || [] === $fields || !array_is_list($fields)) {
            throw InvalidFormSchemaException::because(FormSchemaError::FieldsMissing, '"fields" must be a list of at least one field.');
        }

        $parsed = [];

        foreach ($fields as $index => $field) {
            $parsed[] = $read = FormField::fromSchema($field, $index);

            if (count(array_filter($parsed, static fn (FormField $seen): bool => $seen->id === $read->id)) > 1) {
                throw InvalidFormSchemaException::because(
                    FormSchemaError::IdDuplicate,
                    sprintf('field id "%s" is used twice.', $read->id),
                    $index,
                    'id',
                );
            }
        }

        return new self($parsed);
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(FormTextsInterface $texts, FormUploadLimits $limits): array
    {
        $rules = [];

        foreach ($this->fields as $field) {
            $rules[$field->id] = $field->rules($texts, $limits);
        }

        return $rules;
    }

    /**
     * The custom messages of every field, keyed `<field id>.<rule>`: a field's type decides what a limit means.
     *
     * @return array<string, string>
     */
    public function messages(FormTextsInterface $texts): array
    {
        $messages = [];

        foreach ($this->fields as $field) {
            foreach ($field->messages($texts) as $rule => $message) {
                $messages[$field->id . '.' . $rule] = $message;
            }
        }

        return $messages;
    }

    /**
     * @return array<string, string>
     */
    public function attributes(FormTextsInterface $texts): array
    {
        $attributes = [];

        foreach ($this->fields as $field) {
            $attributes[$field->id] = $field->attribute($texts);
        }

        return $attributes;
    }
}
