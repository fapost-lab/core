---
id: convention-form-field-types
type: convention
status: active
domains:
  - forms
paths:
  - app/Domains/Forms/Validation/FormFieldType.php
  - app/Domains/Forms/Validation/FormFieldConstraint.php
  - app/Domains/Forms/Validation/FormConstraintKind.php
  - "resources/js/shared/forms/**"
  - "tests/Fixtures/forms/**"
reviewed_at: 2026-12-02
---
# Form field types

## Practice

```
Form field type (app/Domains/Forms/Validation/FormFieldType.php, FormFieldConstraint.php,
                 resources/js/shared/forms/fieldComponents.ts)

MAY:      add a constraint of an existing kind; add a constraint kind with its accepts() arm and one
          control in the builder's form editor (FieldSettings.vue)
MUST:     declare its constraints, options and placeholder flags and input type on the enum; have an
          arm in FormField::rules(), messages() and normalize(), every rule it can fail with a contact
          message (a FormValidationMessage case with its en/ru/uk defaults in
          FormsSystemTranslations when no existing one fits); have a renderer in FIELD_RENDERERS; be listed in
          tests/Fixtures/forms/schema-cases.json; have a staff label in lang/{en,ru,uk}/forms.php
          (types.*, and constraints.* for a new constraint)
MUST NOT: rename or remove a type or a constraint name; change what a stored constraint value means;
          name a type as a literal in the form editor; translate an option's value
```

The client's own schema check (`schemaErrors()` in `resources/js/shared/forms/schema.ts`) gives the same first
`FormSchemaError` as `FormSchemaRules` for every case in the fixture; a case it cannot check faithfully (a PCRE
pattern) is marked `serverOnly`.

## Example

`FormFieldType::Phone`: `constraints()` returns `Country` (kind `country`), `inputType()` is `tel`; `FormField::rules()`
checks it with `PhoneAnswer`; `FIELD_RENDERERS.phone` draws `InputField` with `tel`; the fixture lists it with the same
description; the editor shows a two-letter input for the `country` kind without knowing the type.

## Rationale

Snapshots are immutable and a sent link is read against its own version, so every stored type and constraint name must
stay readable forever. The editor is generic so that a new type never touches it, and the fixture fails CI on the side
a change forgot (`FormSchemaCasesTest`, `resources/js/shared/forms/schema.test.ts`)
(`adr-20261130-forms-own-schema-editor`).
