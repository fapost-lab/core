<?php

declare(strict_types=1);

namespace App\Domains\Forms\Validation;

use App\Domains\Forms\Contracts\FormTextsInterface;
use Closure;
use Illuminate\Support\Str;

/**
 * One field of a form schema, read from its stored shape and turned into the Laravel rules its answer must pass.
 *
 * A field is `{id, type, label, required?, placeholder?, options?, validation?}`. `options` belongs to a select: a list
 * of values, each a string or `{value, label}`; the value is what the answer holds, whatever language the label is in.
 * A text — `label`, `placeholder`, an option's `label` — is a string or a map of language code to text, as flow
 * content is; both shapes are read, because a snapshot is never rewritten.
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
    public const string ID_PATTERN = '/^(?!-?[0-9]+$)[A-Za-z0-9_-]+$/';

    /**
     * @param  array<string, mixed>                     $validation
     * @param  list<string>                             $options       the accepted values of a select; empty for every
     *                                                                 other type
     * @param  string|array<array-key, mixed>|null      $labelContent  the label as stored, in every language it has
     * @param  array<string, string|array<array-key, mixed>>  $optionLabels  the label of each option that has one, as
     *                                                                       stored, by option value
     */
    public function __construct(
        public string $id,
        public FormFieldType $type,
        public string $label,
        public bool $required,
        public array $validation,
        public array $options,
        public string|array|null $labelContent = null,
        public array $optionLabels = [],
    ) {
    }

    /**
     * @param  int  $index  the field's position in the schema's field list, named by the exception
     *
     * @throws InvalidFormSchemaException when the field cannot be checked as stored
     */
    public static function fromSchema(mixed $field, int $index = 0): self
    {
        if (!is_array($field)) {
            throw InvalidFormSchemaException::because(FormSchemaError::FieldNotObject, 'a field is not an object.', $index);
        }

        $id = $field['id'] ?? null;

        if (!is_string($id) || 1 !== preg_match(self::ID_PATTERN, $id)) {
            throw InvalidFormSchemaException::because(FormSchemaError::IdInvalid, 'a field id must be letters, digits, "_" or "-".', $index, 'id');
        }

        $type = is_string($field['type'] ?? null) ? FormFieldType::tryFrom($field['type']) : null;

        if (null === $type) {
            throw InvalidFormSchemaException::because(FormSchemaError::TypeUnknown, sprintf('field "%s" has an unknown type.', $id), $index, 'type');
        }

        $validation = $field['validation'] ?? [];

        if (!is_array($validation)) {
            throw InvalidFormSchemaException::because(
                FormSchemaError::ValidationNotObject,
                sprintf('the validation of field "%s" is not an object.', $id),
                $index,
                'validation',
            );
        }

        $required = $field['required'] ?? null;

        if (null !== $required && !is_bool($required)) {
            throw InvalidFormSchemaException::because(
                FormSchemaError::RequiredNotBool,
                sprintf('"required" of field "%s" is not a boolean.', $id),
                $index,
                'required',
            );
        }

        return new self(
            id: $id,
            type: $type,
            label: self::labelText($field['label'] ?? null) ?? $id,
            required: true === $required,
            validation: self::checkedValidation($id, $index, $type, $validation),
            options: $type->hasOptions() ? self::optionValues($id, $index, $field['options'] ?? null) : [],
            labelContent: is_string($field['label'] ?? null) || is_array($field['label'] ?? null) ? $field['label'] : null,
            optionLabels: $type->hasOptions() ? self::optionLabelContents($field['options'] ?? null) : [],
        );
    }

    /**
     * The text a label names the field by when no language is asked for: a string as given, or from a map of language
     * code to text the first non-empty one by language code ({@see FormText::in()}). A contact reads the field by
     * {@see attribute()} instead, in their own language.
     */
    public static function labelText(mixed $label): ?string
    {
        if (is_string($label)) {
            return '' === mb_trim($label) ? null : $label;
        }

        if (!is_array($label)) {
            return null;
        }

        $text = FormText::in($label, null, null);

        return '' === $text ? null : $text;
    }

    /**
     * What a select's option reads as in the contact's language, or null when the value is not one of the options or
     * the option has no text of its own (a plain string option is its value, which the caller already holds).
     */
    public function optionLabel(string $value, FormTextsInterface $texts): ?string
    {
        if (! array_key_exists($value, $this->optionLabels)) {
            return null;
        }

        $text = $texts->text($this->optionLabels[$value]);

        return '' === mb_trim($text) ? null : $text;
    }

    /**
     * The name the contact's messages give the field: its label in their language, else {@see $label}.
     */
    public function attribute(FormTextsInterface $texts): string
    {
        $text = $texts->text($this->labelContent);

        return '' === mb_trim($text) ? $this->label : $text;
    }

    /**
     * The rules the answer to this field must pass, as a list: a pattern or an option value may hold a `|` or a `,`,
     * which a pipe-delimited rule string would split. The rules this class checks itself fail with the contact's
     * message from `$texts`; the framework's rules get theirs from {@see messages()}.
     *
     * @return list<mixed>
     */
    public function rules(FormTextsInterface $texts, FormUploadLimits $limits): array
    {
        $rules = ['bail'];

        if (FormFieldType::Checkbox === $this->type) {
            return [...$rules, ...($this->required ? ['accepted'] : ['nullable', 'boolean'])];
        }

        $rules[] = $this->required ? 'required' : 'nullable';

        return [...$rules, ...match ($this->type) {
            FormFieldType::Text   => $this->textRules(),
            FormFieldType::Number => $this->numberRules($texts->message(FormValidationMessage::Number)),
            FormFieldType::Email  => ['string', 'email:filter'],
            FormFieldType::Phone  => ['string', $this->phoneRule($texts->message(FormValidationMessage::Phone))],
            FormFieldType::Date   => ['string', 'date_format:Y-m-d'],
            FormFieldType::Select => ['string', $this->optionRule($texts->message(FormValidationMessage::Option))],
            FormFieldType::File   => $this->fileRules($texts->message(FormValidationMessage::Invalid), $limits),
        }];
    }

    /**
     * The contact's message for each framework rule {@see rules()} gives this field, by rule name: every rule that can
     * fail has one, so no message reaches a contact in the staff's language. A limit reads per type — characters for a
     * text, a value for a number.
     *
     * @return array<string, string>
     */
    public function messages(FormTextsInterface $texts): array
    {
        $message = static fn (FormValidationMessage $message): string => $texts->message($message);

        $messages = [
            'required' => $message(FormValidationMessage::Required),
            'accepted' => $message(FormValidationMessage::Accepted),
            'boolean'  => $message(FormValidationMessage::Invalid),
            'string'   => $message(FormValidationMessage::Invalid),
        ];

        return [...$messages, ...match ($this->type) {
            FormFieldType::Text => [
                'min'   => $message(FormValidationMessage::TextMinLength),
                'max'   => $message(FormValidationMessage::TextMaxLength),
                'regex' => $message(FormValidationMessage::Pattern),
            ],
            FormFieldType::Number => [
                'numeric' => $message(FormValidationMessage::Number),
                'integer' => $message(FormValidationMessage::Integer),
                'min'     => $message(FormValidationMessage::NumberMin),
                'max'     => $message(FormValidationMessage::NumberMax),
            ],
            FormFieldType::Email => ['email' => $message(FormValidationMessage::Email)],
            FormFieldType::Date  => ['date_format' => $message(FormValidationMessage::Date)],
            FormFieldType::File  => [
                'array' => $message(FormValidationMessage::Invalid),
                'max'   => $message(FormValidationMessage::FileTooMany),
            ],
            FormFieldType::Phone, FormFieldType::Select, FormFieldType::Checkbox => [],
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
            FormFieldType::File   => is_array($value) && [] !== $value ? array_values($value) : null,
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
     * Keeps the constraints this type reads ({@see FormFieldType::constraints()}), after checking each is of its kind;
     * a constraint of the wrong kind makes the schema invalid rather than being dropped, so a limit the author set is
     * never silently lost.
     *
     * @param  array<array-key, mixed>  $validation
     *
     * @return array<string, mixed>
     */
    private static function checkedValidation(string $id, int $index, FormFieldType $type, array $validation): array
    {
        $checked = [];

        foreach ($type->constraints() as $constraint) {
            $name = $constraint->value;

            if (!array_key_exists($name, $validation) || null === $validation[$name]) {
                continue;
            }

            if (!$constraint->kind()->accepts($validation[$name])) {
                throw InvalidFormSchemaException::because(
                    FormSchemaError::ConstraintInvalid,
                    sprintf('field "%s" has an invalid "%s".', $id, $name),
                    $index,
                    'validation.' . $name,
                );
            }

            $checked[$name] = $validation[$name];
        }

        return $checked;
    }

    /**
     * @return list<string>
     */
    private static function optionValues(string $id, int $index, mixed $options): array
    {
        if (!is_array($options) || [] === $options) {
            throw InvalidFormSchemaException::because(
                FormSchemaError::OptionsMissing,
                sprintf('select field "%s" has no options.', $id),
                $index,
                'options',
            );
        }

        $values = [];

        foreach (array_values($options) as $position => $option) {
            $value = is_array($option) ? ($option['value'] ?? null) : $option;

            if (!is_string($value) || '' === $value) {
                throw InvalidFormSchemaException::because(
                    FormSchemaError::OptionValueMissing,
                    sprintf('select field "%s" has an option without a value.', $id),
                    $index,
                    'options.' . $position . '.value',
                );
            }

            // Two options with one value would make an answer name either of them.
            if (in_array($value, $values, true)) {
                throw InvalidFormSchemaException::because(
                    FormSchemaError::OptionValueDuplicate,
                    sprintf('select field "%s" has the option value "%s" twice.', $id, $value),
                    $index,
                    'options.' . $position . '.value',
                );
            }

            $values[] = $value;
        }

        return $values;
    }

    /**
     * The label of each option that has one, by its value; read after {@see optionValues()} has accepted the options.
     *
     * @return array<string, string|array<array-key, mixed>>
     */
    private static function optionLabelContents(mixed $options): array
    {
        $labels = [];

        foreach (is_array($options) ? $options : [] as $option) {
            if (is_array($option) && is_string($option['value'] ?? null) && (is_string($option['label'] ?? null) || is_array($option['label'] ?? null))) {
                $labels[$option['value']] = $option['label'];
            }
        }

        return $labels;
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
     * A file field's answer is the list of handles the uploads returned, never a file: this checks its shape only (a
     * list of distinct ids, at most the field's limit, one at least when required). Whether each handle is an upload
     * of this link and this field is the submission path's, which knows the link.
     *
     * @return list<mixed>
     */
    private function fileRules(string $notHandles, FormUploadLimits $limits): array
    {
        return [
            'array',
            'max:' . $limits->maxFiles($this->validation),
            static function (string $attribute, mixed $value, Closure $fail) use ($notHandles): void {
                $list = is_array($value) ? $value : [];

                // Handles are read case-insensitively by the claim, so two spellings of one handle are a repeat.
                $folded = array_map(static fn (mixed $handle): mixed => is_string($handle) ? mb_strtolower($handle) : $handle, $list);

                if (!array_is_list($list) || count($folded) !== count(array_unique($folded, SORT_REGULAR))) {
                    $fail($notHandles);

                    return;
                }

                foreach ($list as $handle) {
                    if (!is_string($handle) || !Str::isUuid($handle)) {
                        $fail($notHandles);

                        return;
                    }
                }
            },
        ];
    }

    /**
     * @return list<mixed>
     */
    private function numberRules(string $notFinite): array
    {
        // `numeric` comes first even for `integer_only`: the `integer` rule alone takes `true` as 1.
        $rules = ['numeric'];

        if (true === ($this->validation['integer_only'] ?? false)) {
            $rules[] = 'integer';
        }

        // `numeric` takes "1e999", which reads as INF: an answer that cannot be stored as JSON.
        $rules[] = static function (string $attribute, mixed $value, Closure $fail) use ($notFinite): void {
            if (!is_finite((float)$value)) {
                $fail($notFinite);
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
    private function optionRule(string $notOffered): Closure
    {
        $options = $this->options;

        return static function (string $attribute, mixed $value, Closure $fail) use ($options, $notOffered): void {
            if (!in_array($value, $options, true)) {
                $fail($notOffered);
            }
        };
    }

    private function phoneRule(string $notAPhone): Closure
    {
        $country = $this->country();

        return static function (string $attribute, mixed $value, Closure $fail) use ($country, $notAPhone): void {
            if (!is_string($value) || null === PhoneAnswer::toE164($value, $country)) {
                $fail($notAPhone);
            }
        };
    }

    private function country(): ?string
    {
        $country = $this->validation['country'] ?? null;

        return is_string($country) ? $country : null;
    }
}
