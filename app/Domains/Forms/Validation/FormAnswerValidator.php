<?php

declare(strict_types=1);

namespace App\Domains\Forms\Validation;

use App\Domains\Forms\Contracts\FormTextsInterface;
use App\Domains\Forms\Models\FormVersion;
use Illuminate\Contracts\Validation\Factory as ValidationFactory;

/**
 * Checks a submission's answers on the server against the schema of the form version the contact was sent — the
 * check that counts; the renderer's own is a convenience (spec `forms-data-collection`, Validation).
 *
 * Answers are keyed by field id. A key the schema does not have is dropped; a string answer is trimmed (a select's
 * value is compared as given) and an empty one counts as not given. The result carries either every field normalized
 * ({@see FormField::normalize()}) or the messages of each failed field by id. Every message is in the contact's
 * language from `$texts` ({@see FormValidationMessage}), naming the field by its label in that language — never the
 * application's own validation messages, which are the staff's.
 */
final readonly class FormAnswerValidator
{
    public function __construct(private ValidationFactory $validation, private FormUploadLimits $limits)
    {
    }

    /**
     * @param  array<array-key, mixed>  $answers
     *
     * @throws InvalidFormSchemaException when the version's schema cannot be checked
     */
    public function validate(FormVersion $version, array $answers, FormTextsInterface $texts): FormAnswerValidationResult
    {
        return $this->validateAgainst(FormSchemaRules::fromSchema($version->schema), $answers, new OnceReadFormTexts($texts));
    }

    /**
     * @param  array<array-key, mixed>  $answers
     */
    private function validateAgainst(FormSchemaRules $schema, array $answers, FormTextsInterface $texts): FormAnswerValidationResult
    {
        $input = [];

        foreach ($schema->fields as $field) {
            if (array_key_exists($field->id, $answers)) {
                $input[$field->id] = $field->prepare($answers[$field->id]);
            }
        }

        $validator = $this->validation->make($input, $schema->rules($texts, $this->limits), $schema->messages($texts), $schema->attributes($texts));

        if ($validator->fails()) {
            /** @var array<string, list<string>> $errors */
            $errors = $validator->errors()->toArray();

            return FormAnswerValidationResult::failed($errors);
        }

        $normalized = [];

        foreach ($schema->fields as $field) {
            $normalized[$field->id] = $field->normalize($input[$field->id] ?? null);
        }

        return FormAnswerValidationResult::passed($normalized);
    }
}
