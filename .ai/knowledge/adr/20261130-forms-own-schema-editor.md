---
id: adr-20261130-forms-own-schema-editor
type: adr
status: accepted
date: 2026-11-30
domains:
  - forms
  - flow-builder
paths:
  - "app/Domains/Forms/**"
  - app/Http/Controllers/Builder/BuilderFormController.php
  - "resources/js/builder/pages/FormBuilder/**"
  - "resources/js/shared/forms/**"
  - resources/views/builder.blade.php
reviewed_at: 2026-12-10
summary: Why forms are authored in Core's own kit-built schema editor driven by the FormFieldType registry in the Forms domain, instead of a third-party form builder
---
# Forms are authored in Core's own schema editor, a kit-built second page of the builder app, driven by one field type registry in the Forms domain

Approved by the owner at the design gate of task `forms-editor-screen` (spec `forms-data-collection`, phase 3), with the
placement and multilingual changes decided the same day.

## Context

The spec planned to embed an open-source schema editor (MIT only). Checked against the kit, none fit:
`@bpmn-io/form-js` (MIT, mandatory bpmn.io watermark), `@formio/js` (MIT, Bootstrap look, no Tailwind templates, its
own schema), SurveyJS Creator and Vueform Builder (commercial), form-create (Element Plus), React builders (a second
framework in the console). The owner's worry was not the first version but the cost of every later improvement.

## Decision

- **Own editor, small and extensible rather than complete.** MVP is the existing schema
  `{fields: [{id, type, label, required, placeholder, options, validation}]}` and seven types. Conditional logic, steps,
  computed fields, file/contact/location fields (*file fields amended by `adr-20261210-forms-file-answers`: `file` is a type since 2026-12-10*), static text, defaults, radio/multi-select, scales, custom error texts,
  help text, a contact-facing title, templates, version history and JSON import/export are out until needed.
- **One registry.** `FormFieldType` describes each type once: `constraints()` (`FormFieldConstraint`, each of a
  `FormConstraintKind` that decides both the server check and the editor control), `hasOptions()`, `hasPlaceholder()`,
  `inputType()`. The server check (`FormField`) reads it; the editor gets it as the `fieldTypes` prop and holds no type
  literal; the renderer keeps a component per type (`resources/js/shared/forms/fieldComponents.ts`).
  `tests/Fixtures/forms/schema-cases.json` holds the registry and the invalid schemas both sides must refuse with the
  same `FormSchemaError` code at the same place (`serverOnly` for a PCRE pattern the client cannot compile).
- **Schema errors carry a code, a field index and an attribute** (`InvalidFormSchemaException`); the message stays
  English for the log, staff read `forms.schema_errors.<code>`. A repeated option value is now refused.
- **Every write is checked** by `FormSchemaRules` in `FormAuthoringService` before it reaches `FormRepository`.
  `FormRepository::save()` checks the version the editor loaded under the row lock first (a stale save writes nothing,
  name included), renames without a new version, and adds a version only when the schema differs (keys sorted, strict).
- **Texts are `string | {language: text}`**, read in both shapes forever. The editor writes the base language on the
  Fields tab (as the flow builder does) and translations on a Translations tab; a translation into a language the tenant
  removed is dropped on save. Field ids (`f_` + 8) and option values (`o_` + 8) are generated, hidden and never edited.
- **Placement.** The editor is the builder app's second page: `builder.forms.show|update` (`/builder/forms/{form}`),
  `Builder\BuilderFormController`, `resources/js/builder/pages/FormBuilder/*`, built from `@fapost/ui`. The console
  keeps the list (`Console\FormController`) and reaches the editor by a full page load. The flow builder is not
  migrated: `builder.blade.php` loads `ui.css` for `FormBuilder/*` pages and `builder.css` for the others, never both,
  and `builder/app.ts` loads `FormBuilder/*` pages lazily, so the flow builder page carries none of the form editor's
  styles. The flow builder's own component styles still reach the form page with the app entry; they are all scoped
  (`data-v-*`) and style nothing there.
- **Amends `adr-20261130-forms-schema-version-snapshots`** ("reads are bounded by the current tenant and by the owning
  assistant"): the builder URL carries no assistant, so the editor finds a form within the tenant
  (`FormRepository::findInTenant`) and `FormPolicy` requires access to the form's own assistant, as the flow builder
  does for a flow. Snapshot reads (`findVersion`) stay bound to the assistant.
  The owner approved this amendment on 2026-11-30, after the architecture review raised it (finding F6).
- **The preview is the contact's renderer.** `resources/js/shared/forms/FormRenderer.vue` serves the mini app and the
  editor's previews; its own light palette is the contact's screen, not the kit's.
- **Access** is `Permission::ManageForms` (content group, admin and content_manager) through `FormPolicy`.

## Alternatives

- The checked third-party editors, rejected for the reasons above.
- Describing types in TypeScript, or generating TS from PHP: a second source, or a generator the project does not have;
  staff labels must come from the server anyway.
- A console preview built from kit inputs: cheaper, but the editor and the contact would see different forms.
- A language switcher on every input, or `LocalizedField` per text: rejected at the gate for the builder's approach.
- The editor as a console screen: rejected by the owner so the two builders can be changed together.

## Consequences

- A new type costs an enum case with its description, a `rules()`/`normalize()` arm, a renderer, its fixture entry and
  its staff label (`lang/*/forms.php`); the editor does not change. A new constraint kind costs one `accepts()` arm and
  one editor control.
- Type and constraint names are never renamed or removed: snapshots are immutable.
- The builder serves two stylesheets; a builder page must say which one it takes.
- Deleting a form is allowed while nothing can reference one; the `form` node must add a guard against deleting a form
  a flow or an open session uses.
