<?php

declare(strict_types=1);

namespace App\Domains\Forms\Validation;

/**
 * The kinds of field a form schema may hold, and so the kinds of answer the server checks. Each case describes itself
 * once — the constraints it reads, whether it has options or a placeholder, how it is typed in — and the server's
 * schema check, the builder's form editor and the renderer all read that description.
 *
 * `text`, `select` and `checkbox` are the mini app renderer's own; `number`, `email`, `phone` and `date` are the textual
 * kinds an `input` node already accepts, carried over by name (Forms does not depend on Flow, so the enum is not
 * shared). `file` is the one field whose answer is not typed in: the contact uploads each file first and the answer lists the handles the uploads returned (`FormUpload`). Contact and location answers are not form fields yet.
 *
 * A case is never renamed or removed: snapshots are immutable and are read against the type names they were saved with.
 * A new case also needs its arm in {@see FormField::rules()}, a renderer in `resources/js/shared/forms/fieldComponents.ts`,
 * its line in `tests/Fixtures/forms/schema-cases.json` and its staff label in `lang/{en,ru,uk}/forms.php`
 * (`conventions/form-field-types.md`).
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
    case File     = 'file';

    /**
     * The constraints a field of this type reads from its `validation`; any other key there is ignored.
     *
     * @return list<FormFieldConstraint>
     */
    public function constraints(): array
    {
        return match ($this) {
            self::Text   => [FormFieldConstraint::MinLength, FormFieldConstraint::MaxLength, FormFieldConstraint::Pattern],
            self::Number => [FormFieldConstraint::Min, FormFieldConstraint::Max, FormFieldConstraint::IntegerOnly],
            self::Phone  => [FormFieldConstraint::Country],
            self::File   => [FormFieldConstraint::MaxFiles, FormFieldConstraint::MaxSizeMb, FormFieldConstraint::Accept],
            default      => [],
        };
    }

    /**
     * Whether the field offers a fixed list of options, one of whose values is the answer.
     */
    public function hasOptions(): bool
    {
        return self::Select === $this;
    }

    /**
     * Whether the field shows a placeholder while it is empty.
     */
    public function hasPlaceholder(): bool
    {
        return match ($this) {
            self::Checkbox, self::Date, self::File => false,
            default                                => true,
        };
    }

    /**
     * How the answer is typed in, as an HTML input type; null for a field that is not a text input.
     */
    public function inputType(): ?string
    {
        return match ($this) {
            self::Text                               => 'text',
            self::Number                             => 'number',
            self::Email                              => 'email',
            self::Phone                              => 'tel',
            self::Date                               => 'date',
            self::Select, self::Checkbox, self::File => null,
        };
    }
}
