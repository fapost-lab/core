---
id: adr-20261130-forms-schema-version-snapshots
type: adr
status: accepted
date: 2026-11-30
domains:
  - forms
paths:
  - "app/Domains/Forms/**"
  - "database/migrations/tenant/*forms*"
summary: Why a form keeps its current schema on forms plus an immutable per-version snapshot in form_versions (changed only through FormRepository under a row lock, cascading with the assistant) instead of one overwritten row
reviewed_at: 2026-11-30
---
# A form keeps its current schema on `forms` and an immutable snapshot of every schema version in `form_versions`

Approved by the owner at the design gate of task `forms-domain-model` (spec `forms-data-collection`, phase 1).

## Context

The spec stores a form as `forms` (ULID, `schema`, `version`, `assistant_id`) and has a session snapshot `form_version`
when the link is sent, the way it snapshots `flow_version`. It leaves open whether an old link renders the schema as it
was when sent or the form's current schema. A single row whose `schema` is overwritten loses every earlier schema, which
settles that question for "current" before phase 2 asks it, and leaves an answer submitted under an older version with
no schema to be read against. Flows already solve the same problem with a mutable draft and immutable
`flow_definitions(flow_id, version)`.

## Decision

- `forms` holds the current `schema` and its `version` (from 1), a `name` for pickers, and the owning `assistant_id`
  (`cascadeOnDelete`: a form goes with its assistant).
- `form_versions(form_id, version, schema)`, unique on `(form_id, version)`, holds the schema of every version, the
  current one included. A snapshot is written once and never updated (`FormVersion` throws on `updating`); it goes with
  its form.
- `schema` and `version` are not mass-assignable on `Form`. Only `FormRepository` changes them: creating a form writes
  version 1 and its snapshot; a schema change reads the row under `lockForUpdate`, raises the version by one and writes
  the new snapshot in the same transaction, so the current version always has its snapshot and no two changes take one
  number.
- Reads are bounded by the current tenant and by the owning assistant, snapshots included
  (`findVersion(formId, assistantId, version)`).

## Alternatives

- One `forms` table with an overwritten `schema` and a version counter (the spec's literal shape): one table less, but
  the schema a contact saw is lost on the next edit; changing that after phase 2 is a data migration.
- `restrictOnDelete` to the assistant (as `channels`): deleting an assistant with forms would fail; data an assistant
  owns (broadcasts, conversations) cascades.

## Consequences

- Phase 2 can render an old link from its snapshot or from the current version; either answer stays open.
- Every schema change adds a row; nothing prunes old snapshots. Deleting a form, and what happens to flows that point
  at it, is decided with the authoring screen (phase 3).
- The schema is stored as given; its shape belongs to the editor (not chosen yet). The `array` cast reads an empty JSON
  object back as `[]`, as for flow drafts and definitions.
