<?php

declare(strict_types=1);

namespace App\Domains\Forms\Validation;

/**
 * A form schema turned into Laravel validation rules: one rule list per field, keyed by the field id, and the field
 * labels as the attribute names the error messages use.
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
    public function rules(): array
    {
        $rules = [];

        foreach ($this->fields as $field) {
            $rules[$field->id] = $field->rules();
        }

        return $rules;
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        $attributes = [];

        foreach ($this->fields as $field) {
            $attributes[$field->id] = $field->label;
        }

        return $attributes;
    }
}
