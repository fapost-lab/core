<?php

declare(strict_types=1);

namespace App\Domains\Forms\Services;

use App\Domains\Forms\Contracts\FormTextsInterface;

/**
 * A form version's schema as one contact sees it: every author's text — a field's `label` and `placeholder`, an
 * option's `label` — replaced by its text in the contact's language, so the renderer shows strings and picks no
 * language of its own. An option's `value` is what the answer holds and is never translated; an option given as a
 * plain string is its own value and label and stays as it is. Everything else in the schema is kept as stored.
 */
final readonly class FormTextLocalizer
{
    /**
     * @param  array<array-key, mixed>  $schema
     *
     * @return array<array-key, mixed>
     */
    public function localize(array $schema, FormTextsInterface $texts): array
    {
        if (!is_array($schema['fields'] ?? null)) {
            return $schema;
        }

        $schema['fields'] = array_map(
            fn (mixed $field): mixed => is_array($field) ? $this->field($field, $texts) : $field,
            $schema['fields'],
        );

        return $schema;
    }

    /**
     * @param  array<array-key, mixed>  $field
     *
     * @return array<array-key, mixed>
     */
    private function field(array $field, FormTextsInterface $texts): array
    {
        foreach (['label', 'placeholder'] as $key) {
            if (array_key_exists($key, $field) && (is_string($field[$key]) || is_array($field[$key]))) {
                $field[$key] = $texts->text($field[$key]);
            }
        }

        if (is_array($field['options'] ?? null)) {
            $field['options'] = array_map(
                static function (mixed $option) use ($texts): mixed {
                    if (!is_array($option) || !(is_string($option['label'] ?? null) || is_array($option['label'] ?? null))) {
                        return $option;
                    }

                    $label = $texts->text($option['label']);

                    // An option without a text in any language is shown by its value, as the renderer does.
                    $option['label'] = '' === mb_trim($label) && is_string($option['value'] ?? null) ? $option['value'] : $label;

                    return $option;
                },
                $field['options'],
            );
        }

        return $field;
    }
}
