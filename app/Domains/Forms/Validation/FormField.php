<?php

declare(strict_types=1);

namespace App\Domains\Forms\Validation;

use Closure;

/**
 * One field of a form schema, read from its stored shape and turned into the Laravel rules its answer must pass.
 *
 * A field is `{id, type, label, required?, placeholder?, options?, validation?}`. `options` belongs to a select: a list
 * of values, each a string or `{value, label}`; the value is what the answer holds, whatever language the label is in.
 * `validation` carries the constraints under the names an `input` node uses for the same kind of answer:
 * `min_length`, `max_length` and `pattern` for text, `min`, `max` and `integer_only` for a number, `country` (an ISO
 * region) for a phone given without its `+` prefix. Anything else the field carries — the placeholder, the editor's own
 * keys — is not the server's to check and is ignored.
 */
final readonly class FormField
{
    /**
     * A field id is a plain string key: a `.` or `*` in it would be read by the validator as a nested or wildcard
     * path, and an id that reads as an integer (`123`, `-1`) would become an integer array key.
     */
    private const string ID_PATTERN = '/^(?!-?[0-9]+$)[A-Za-z0-9_-]+$/';

    /**
     * @param  array<string, mixed>  $validation
     * @param  list<string>          $options     the accepted values of a select; empty for every other type
     */
    public function __construct(
        public string $id,
        public FormFieldType $type,
        public string $label,
        public bool $required,
        public array $validation,
        public array $options,
    ) {
    }

    /**
     * @throws InvalidFormSchemaException when the field cannot be checked as stored
     */
    public static function fromSchema(mixed $field): self
    {
        if (!is_array($field)) {
            throw InvalidFormSchemaException::because('a field is not an object.');
        }

        $id = $field['id'] ?? null;

        if (!is_string($id) || 1 !== preg_match(self::ID_PATTERN, $id)) {
            throw InvalidFormSchemaException::because('a field id must be letters, digits, "_" or "-".');
        }

        $type = is_string($field['type'] ?? null) ? FormFieldType::tryFrom($field['type']) : null;

        if (null === $type) {
            throw InvalidFormSchemaException::because(sprintf('field "%s" has an unknown type.', $id));
        }

        $validation = $field['validation'] ?? [];

        if (!is_array($validation)) {
            throw InvalidFormSchemaException::because(sprintf('the validation of field "%s" is not an object.', $id));
        }

        $label    = $field['label'] ?? null;
        $required = $field['required'] ?? null;

        if (null !== $required && !is_bool($required)) {
            throw InvalidFormSchemaException::because(sprintf('"required" of field "%s" is not a boolean.', $id));
        }

        return new self(
            id: $id,
            type: $type,
            label: is_string($label) && '' !== mb_trim($label) ? $label : $id,
            required: true === $required,
            validation: self::checkedValidation($id, $type, $validation),
            options: FormFieldType::Select === $type ? self::optionValues($id, $field['options'] ?? null) : [],
        );
    }

    /**
     * The rules the answer to this field must pass, as a list: a pattern or an option value may hold a `|` or a `,`,
     * which a pipe-delimited rule string would split.
     *
     * @return list<mixed>
     */
    public function rules(): array
    {
        $rules = ['bail'];

        if (FormFieldType::Checkbox === $this->type) {
            return [...$rules, ...($this->required ? ['accepted'] : ['nullable', 'boolean'])];
        }

        $rules[] = $this->required ? 'required' : 'nullable';

        return [...$rules, ...match ($this->type) {
            FormFieldType::Text   => $this->textRules(),
            FormFieldType::Number => $this->numberRules(),
            FormFieldType::Email  => ['string', 'email:filter'],
            FormFieldType::Phone  => ['string', $this->phoneRule()],
            FormFieldType::Date   => ['string', 'date_format:Y-m-d'],
            FormFieldType::Select => ['string', $this->optionRule()],
        }];
    }

    /**
     * The stored form of an answer that passed {@see rules()}: a number as an int (`integer_only`) or a float, a phone
     * in E.164, a checkbox as a bool (false when not ticked), any other answer as the string given; an optional field
     * left empty is null.
     */
    public function normalize(mixed $value): mixed
    {
        if (FormFieldType::Checkbox === $this->type) {
            return in_array($value, [true, 1, '1', 'true', 'yes', 'on'], true);
        }

        if (null === $value) {
            return null;
        }

        return match ($this->type) {
            FormFieldType::Number => true === ($this->validation['integer_only'] ?? false) ? (int)$value : (float)$value,
            FormFieldType::Phone  => PhoneAnswer::toE164((string)$value, $this->country()),
            default               => $value,
        };
    }

    /**
     * The answer as the submission holds it, before the rules: a string is trimmed (a select's value is compared as
     * given) and an empty one counts as not given; anything else is left to the rules.
     */
    public function prepare(mixed $value): mixed
    {
        if (!is_string($value)) {
            return $value;
        }

        $prepared = FormFieldType::Select === $this->type ? $value : mb_trim($value);

        return '' === $prepared ? null : $prepared;
    }

    /**
     * Keeps the constraints this type reads, after checking each is of a kind the rules can use; a constraint of the
     * wrong kind makes the schema invalid rather than being dropped, so a limit the author set is never silently lost.
     *
     * @param  array<array-key, mixed>  $validation
     *
     * @return array<string, mixed>
     */
    private static function checkedValidation(string $id, FormFieldType $type, array $validation): array
    {
        $checks = match ($type) {
            FormFieldType::Text => [
                'min_length' => static fn (mixed $value): bool => is_int($value) && $value >= 0,
                'max_length' => static fn (mixed $value): bool => is_int($value) && $value >= 0,
                'pattern'    => static fn (mixed $value): bool => is_string($value) && '' !== $value
                    && false !== @preg_match($value, ''),
            ],
            FormFieldType::Number => [
                'min'          => static fn (mixed $value): bool => is_int($value) || is_float($value),
                'max'          => static fn (mixed $value): bool => is_int($value) || is_float($value),
                'integer_only' => static fn (mixed $value): bool => is_bool($value),
            ],
            FormFieldType::Phone => [
                'country' => static fn (mixed $value): bool => is_string($value) && 1 === preg_match('/^[A-Z]{2}$/', $value),
            ],
            default => [],
        };

        $checked = [];

        foreach ($checks as $name => $isValid) {
            if (!array_key_exists($name, $validation) || null === $validation[$name]) {
                continue;
            }

            if (!$isValid($validation[$name])) {
                throw InvalidFormSchemaException::because(sprintf('field "%s" has an invalid "%s".', $id, $name));
            }

            $checked[$name] = $validation[$name];
        }

        return $checked;
    }

    /**
     * @return list<string>
     */
    private static function optionValues(string $id, mixed $options): array
    {
        if (!is_array($options) || [] === $options) {
            throw InvalidFormSchemaException::because(sprintf('select field "%s" has no options.', $id));
        }

        $values = [];

        foreach ($options as $option) {
            $value = is_array($option) ? ($option['value'] ?? null) : $option;

            if (!is_string($value) || '' === $value) {
                throw InvalidFormSchemaException::because(sprintf('select field "%s" has an option without a value.', $id));
            }

            $values[] = $value;
        }

        return $values;
    }

    /**
     * @return list<mixed>
     */
    private function textRules(): array
    {
        $rules = ['string'];

        if (isset($this->validation['min_length'])) {
            $rules[] = 'min:' . $this->validation['min_length'];
        }

        if (isset($this->validation['max_length'])) {
            $rules[] = 'max:' . $this->validation['max_length'];
        }

        if (isset($this->validation['pattern'])) {
            $rules[] = 'regex:' . $this->validation['pattern'];
        }

        return $rules;
    }

    /**
     * @return list<mixed>
     */
    private function numberRules(): array
    {
        // `numeric` comes first even for `integer_only`: the `integer` rule alone takes `true` as 1.
        $rules = ['numeric'];

        if (true === ($this->validation['integer_only'] ?? false)) {
            $rules[] = 'integer';
        }

        // `numeric` takes "1e999", which reads as INF: an answer that cannot be stored as JSON.
        $rules[] = static function (string $attribute, mixed $value, Closure $fail): void {
            if (!is_finite((float)$value)) {
                $fail('The :attribute field must be a finite number.');
            }
        };

        if (isset($this->validation['min'])) {
            $rules[] = 'min:' . $this->validation['min'];
        }

        if (isset($this->validation['max'])) {
            $rules[] = 'max:' . $this->validation['max'];
        }

        return $rules;
    }

    /**
     * The select's own membership check, compared strictly: `Rule::in` turns the options into a CSV string and back,
     * which an option ending in a backslash breaks for every option.
     */
    private function optionRule(): Closure
    {
        $options = $this->options;

        return static function (string $attribute, mixed $value, Closure $fail) use ($options): void {
            if (!in_array($value, $options, true)) {
                $fail('The selected :attribute is invalid.');
            }
        };
    }

    private function phoneRule(): Closure
    {
        $country = $this->country();

        return static function (string $attribute, mixed $value, Closure $fail) use ($country): void {
            if (!is_string($value) || null === PhoneAnswer::toE164($value, $country)) {
                $fail('The :attribute field must be a valid phone number.');
            }
        };
    }

    private function country(): ?string
    {
        $country = $this->validation['country'] ?? null;

        return is_string($country) ? $country : null;
    }
}
