---
id: domain-forms
type: domain
status: active
summary: "Forms an assistant owns: current schema and immutable version snapshots; storage only, the runtime depends on it"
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
(`adr-20261130-forms-schema-version-snapshots`). The domain stores forms; it does not send them, render them, validate
answers or resume a flow. Those are the `form` node, the submission path and the mini app, built in later phases on
top of it.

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
