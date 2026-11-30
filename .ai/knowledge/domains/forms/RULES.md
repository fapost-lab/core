---
id: rule-forms
type: rule
status: active
summary: Snapshots are immutable and written with every version through FormRepository; reads scoped to tenant and owning assistant; no dependency on the runtime
domains:
  - forms
topics: []
load: domain
requires: []
paths:
  - "app/Domains/Forms/**"
  - "database/migrations/tenant/*forms*"
reviewed_at: 2026-11-30
---
# Forms rules

## Invariants

- **The current version of a form always has its snapshot, and a snapshot never changes.** `schema` and `version` are
  changed only through `FormRepository` (they are not mass-assignable on `Form`), which raises the version under a
  row lock and writes the snapshot in the same transaction; `FormVersion` throws on update. Why: a link sent under a
  version is rendered and its answers read against that version's schema
  (`adr-20261130-forms-schema-version-snapshots`). Enforced: `FormRepositoryTest`.
- **A form and its snapshots are read only within the current tenant and through the assistant that owns the form.**
  Why: one assistant's form id must not reach another assistant's data. Enforced: `FormRepositoryTest`.

## Rules

- **Forms does not depend on Flow, Messaging, Channels or Conversation.** Why: the runtime and the channels read
  forms; a dependency back would tie the storage to the runtime. Enforced: `tests/Architecture/FormsBoundariesTest.php`.
