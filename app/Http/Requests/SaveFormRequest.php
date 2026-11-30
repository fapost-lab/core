<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Domains\Forms\Services\FormAuthoringService;
use App\Domains\Forms\Validation\FormFieldType;
use App\Domains\Forms\Validation\FormSchemaRules;
use App\Domains\Forms\Validation\InvalidFormSchemaException;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * A form as the builder's schema editor saves it: its name, its schema and the version the editor loaded.
 *
 * The rules bound the size of what is stored (fields, options, text length) and the languages of its texts: a text is
 * a map of language code to text over the tenant's content languages, with the base language required where the
 * editor writes it. {@see formSchema()} keeps only what the schema format knows — a field's own keys, the constraints
 * its type reads, the options of a type that has them — and {@see after()} then runs the same check the server reads
 * answers with ({@see FormSchemaRules}), so its error shows under the field it names (`schema.fields.2.options`).
 */
final class SaveFormRequest extends FormRequest
{
    public const int MAX_FIELDS = 50;

    public const int MAX_OPTIONS = 100;

    public const int MAX_TEXT_LENGTH = 255;

    /** A pattern is a PCRE with its delimiters; longer than this, it is not one an operator writes by hand. */
    public const int MAX_PATTERN_LENGTH = 500;

    /**
     * Needs `update` on the form in the route; a form of another tenant, or an id that is not one, is a 404.
     */
    public function authorize(FormAuthoringService $forms): bool
    {
        $user = $this->user();

        return null !== $user && $user->can('update', $forms->findInTenant((string) $this->route('form')));
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        $text         = $this->localizedText(required: true);
        $optionalText = $this->localizedText(required: false);

        return [
            'name'                               => ['required', 'string', 'max:' . self::MAX_TEXT_LENGTH],
            'version'                            => ['required', 'integer', 'min:1'],
            'schema'                             => ['required', 'array'],
            'schema.fields'                      => ['present', 'array', 'list', 'max:' . self::MAX_FIELDS],
            'schema.fields.*'                    => ['array'],
            'schema.fields.*.id'                 => ['required', 'string', 'max:64'],
            'schema.fields.*.type'               => ['required', 'string', 'max:32'],
            'schema.fields.*.label'              => ['required', $text],
            'schema.fields.*.placeholder'        => ['nullable', $optionalText],
            'schema.fields.*.required'           => ['sometimes', 'boolean'],
            'schema.fields.*.options'            => ['nullable', 'array', 'list', 'max:' . self::MAX_OPTIONS],
            'schema.fields.*.options.*'          => ['array'],
            'schema.fields.*.options.*.value'    => ['required', 'string', 'max:' . self::MAX_TEXT_LENGTH],
            'schema.fields.*.options.*.label'    => ['required', $text],
            'schema.fields.*.validation'         => ['nullable', 'array'],
            'schema.fields.*.validation.pattern' => ['nullable', 'string', 'max:' . self::MAX_PATTERN_LENGTH],
        ];
    }

    /**
     * @return list<Closure(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            try {
                FormSchemaRules::fromSchema($this->formSchema());
            } catch (InvalidFormSchemaException $exception) {
                $key = null === $exception->fieldIndex
                    ? 'schema.fields'
                    : 'schema.fields.' . $exception->fieldIndex . (null === $exception->attribute ? '' : '.' . $exception->attribute);

                $validator->errors()->add($key, (string) __('forms.schema_errors.' . $exception->error->value));
            }
        }];
    }

    public function formName(): string
    {
        return mb_trim((string) $this->validated('name'));
    }

    public function expectedVersion(): int
    {
        return (int) $this->validated('version');
    }

    /**
     * The schema as it is stored: per field its own keys only, texts without empty translations, a placeholder and
     * options only for a type that has them, and of `validation` only the constraints the type reads that are set.
     * A field of an unknown type keeps its type, so the schema check names it.
     *
     * @return array{fields: list<array<string, mixed>>}
     */
    public function formSchema(): array
    {
        /** @var array<array-key, mixed> $fields */
        $fields = (array) $this->input('schema.fields', []);
        $schema = [];

        foreach (array_values($fields) as $field) {
            if (!is_array($field)) {
                $schema[] = $field;

                continue;
            }

            $type   = is_string($field['type'] ?? null) ? FormFieldType::tryFrom($field['type']) : null;
            $stored = [
                'id'       => $field['id'] ?? null,
                'type'     => $field['type'] ?? null,
                'label'    => $this->text($field['label'] ?? null),
                'required' => $field['required'] ?? false,
            ];

            $placeholder = $this->text($field['placeholder'] ?? null);

            if (null !== $type && $type->hasPlaceholder() && [] !== $placeholder) {
                $stored['placeholder'] = $placeholder;
            }

            if (null !== $type && $type->hasOptions()) {
                $stored['options'] = array_map(
                    fn (mixed $option): mixed => is_array($option)
                        ? ['value' => $option['value'] ?? null, 'label' => $this->text($option['label'] ?? null)]
                        : $option,
                    array_values((array) ($field['options'] ?? [])),
                );
            }

            $validation = [];

            foreach ($type?->constraints() ?? [] as $constraint) {
                $value = is_array($field['validation'] ?? null) ? ($field['validation'][$constraint->value] ?? null) : null;

                if (null !== $value && '' !== $value) {
                    $validation[$constraint->value] = $value;
                }
            }

            if ([] !== $validation) {
                $stored['validation'] = $validation;
            }

            $schema[] = $stored;
        }

        return ['fields' => $schema];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'name' => mb_strtolower((string) __('forms.fields.name')),
        ];
    }

    /**
     * The languages of a text that hold one, trimmed, among the tenant's content languages: a translation into a
     * language the tenant has since removed is dropped, as nobody can read it any more.
     *
     * @return array<string, string>
     */
    private function text(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        $languages = $this->container->make(FormContentLanguages::class)->all();
        $texts     = [];

        foreach ($value as $code => $text) {
            if (is_string($code) && in_array($code, $languages, true) && is_string($text) && '' !== mb_trim($text)) {
                $texts[$code] = mb_trim($text);
            }
        }

        ksort($texts, SORT_STRING);

        return $texts;
    }

    /**
     * A text of a form as the editor sends it: an object of language code to text, each of the tenant's content
     * languages at most {@see MAX_TEXT_LENGTH}; a required one has the base language filled in.
     */
    private function localizedText(bool $required): Closure
    {
        $languages = $this->container->make(FormContentLanguages::class);

        return static function (string $attribute, mixed $value, Closure $fail) use ($languages, $required): void {
            if (!is_array($value) || array_is_list($value) && [] !== $value) {
                $fail(__('forms.text_errors.not_localized'));

                return;
            }

            foreach ($value as $code => $text) {
                // A language the tenant no longer uses is dropped from what is stored ({@see text()}), never refused:
                // the editor cannot remove it, and refusing it would lock the form.
                if (!in_array($code, $languages->all(), true)) {
                    continue;
                }

                if (null !== $text && (!is_string($text) || mb_strlen($text) > self::MAX_TEXT_LENGTH)) {
                    $fail(__('forms.text_errors.too_long', ['max' => self::MAX_TEXT_LENGTH]));

                    return;
                }
            }

            $base = $value[$languages->base()] ?? null;

            if ($required && (!is_string($base) || '' === mb_trim($base))) {
                $fail(__('forms.text_errors.base_required', ['language' => mb_strtoupper($languages->base())]));
            }
        };
    }
}
