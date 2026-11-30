---
id: domain-forms
type: domain
status: active
summary: "Forms an assistant owns: current schema, immutable version snapshots, the schema format the server reads and the server-side check of answers; the runtime depends on it"
domains:
  - forms
topics: []
load: domain
paths:
  - "app/Domains/Forms/**"
  - "database/migrations/tenant/*forms*"
  - "tests/Feature/Domains/Forms/**"
  - tests/Architecture/FormsBoundariesTest.php
reviewed_at: 2026-11-30
---
# Forms

## Responsibility

Forms an assistant owns, for collecting several fields on one screen (spec `forms-data-collection`): the current
schema and its version on `forms`, and an immutable snapshot of every version in `form_versions`
(`adr-20261130-forms-schema-version-snapshots`), and the server-side check of submitted answers against a version's
schema. The domain does not send forms, render them or resume a flow. Those are the `form` node, the submission path
and the mini app, built in later phases on top of it.

## Schema format

The schema's shape is the editor's (not chosen yet); what the server reads of it is the mini app renderer's shape,
`{fields: [{id, type, label, required?, placeholder?, options?, validation?}]}` (task `forms-answer-validation`).
Types: `text`, `select`, `checkbox` (the renderer's) and `number`, `email`, `phone`, `date` (the textual kinds of an
`input` node, by name: Forms does not share Flow's enum). `options` holds strings or `{value, label}`; the value is
what an answer holds, whatever the label's language. `validation` uses the `input` node's constraint names
(`min_length`, `max_length`, `pattern`, `min`, `max`, `integer_only`, `country`). File, contact and location answers
are not form fields: files come through the media pipeline in phase 4. The renderer's TypeScript `FormField` type does
not yet know `{value, label}` options, `validation` or the textual types; rendering the real schema is phase 2's.

`FormAnswerValidator` turns the schema into Laravel rules (`FormSchemaRules`, `FormField`) and returns every field
normalized (number as float or int, phone in E.164, checkbox as bool, empty optional as null) or the messages of each
failed field by id; keys the schema lacks are dropped. Error texts are the framework's validation messages with the
label as the attribute; their translation through the content chain is phase 2's. The phone parse repeats Flow's
`InputValidator` on purpose (the boundary below), without an assistant country list.

## Boundaries

- Forms depends on the Assistant model (the owner), the Tenancy contracts and `fapost/support`; it does not depend on
  Flow, Messaging, Channels or Conversation (`FormsBoundariesTest`). The runtime depends on Forms, never the other way.
- A form goes with its assistant (foreign key `cascadeOnDelete`), and its snapshots with the form.
- No policy, permission or screen exists yet: the authoring screen and its `FormPolicy` come with phase 3, under the
  assistant rule that anything one assistant owns is authorized by a permission and access to that assistant.

## Entry points

- `app/Domains/Forms/Repositories/FormRepository.php` — create, find and list within an assistant, change the schema,
  read a version's snapshot.
- `app/Domains/Forms/Models/Form.php`, `FormVersion.php`; the tenant migration `*_create_forms_table.php`.
- `app/Domains/Forms/Validation/FormAnswerValidator.php` — checks a submission against a `FormVersion`'s schema.
