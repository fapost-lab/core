---
id: rule-forms
type: rule
status: active
summary: Snapshots immutable and written with every version through FormRepository; reads scoped to tenant and owning assistant; answers never accepted against an uncheckable schema; every form link accepted at most once (a hosted link single-use), and verifying or inspecting a token never writes; no dependency on the runtime
domains:
  - forms
topics: []
load: domain
requires: []
paths:
  - "app/Domains/Forms/**"
  - "database/migrations/tenant/*forms*"
  - "database/migrations/tenant/*form_link_token*"
  - "database/migrations/tenant/*form_submissions*"
reviewed_at: 2026-12-02
---
# Forms rules

## Invariants

- **The current version of a form always has its snapshot, and a snapshot never changes.** `schema` and `version` are
  changed only through `FormRepository` (they are not mass-assignable on `Form`), which raises the version under a
  row lock and writes the snapshot in the same transaction; `FormVersion` throws on update. Why: a link sent under a
  version is rendered and its answers read against that version's schema
  (`adr-20261130-forms-schema-version-snapshots`). Enforced: `FormRepositoryTest`.
- **A form and its snapshots are read only within the current tenant and through the assistant that owns the form.**
  The builder's editor, whose URL carries no assistant, is the one reader that finds a form within the tenant
  (`FormRepository::findInTenant`); it opens the form only when `FormPolicy` grants access to the form's own assistant
  (`adr-20261130-forms-own-schema-editor`). Why: one assistant's form id must not reach another assistant's data.
  Enforced: `FormRepositoryTest`, `BuilderFormEditorTest`.
- **A schema is checked before it is written.** `FormAuthoringService` runs `FormSchemaRules` on every create and save,
  so no version holds a schema the server cannot check answers against; a save against a version that is no longer
  current writes nothing. Enforced: `FormAuthoringServiceTest`, `BuilderFormEditorTest`.

- **Answers are never accepted against a schema the server cannot check.** No or an empty field list, an unknown
  type, a field id that is not a plain string key (`.`, `*`, digits only), a repeated id, a select without options,
  a constraint or `required` of the wrong kind: `InvalidFormSchemaException`, never rules that let answers through.
  Why: the server check is the one that counts; the renderer's is a convenience (spec `forms-data-collection`).
  Enforced: `FormAnswerValidatorTest`.

- **A hosted-page form link token is used at most once, also under concurrent requests.** `consume()` inserts the mark
  keyed by the token id with `ON CONFLICT DO NOTHING` and never reads it first; an insert-then-catch would abort the
  caller's transaction on Postgres. It writes on the current connection without a transaction of its own, so a caller
  that resumes the flow in a transaction rolls the mark back with it. Marks are removed only an hour after their token
  expired, so a worker whose clock lags cannot reuse a token whose mark a faster clock already removed. Enforced:
  `FormLinkTokenServiceTest`.
- **Verifying or inspecting a form link token never writes, and nothing of a token is written to the database before
  its signature, expiry, audience and binding are checked.** The expected binding is the caller's — the tenant from the current
  tenant context, the session, node and form version from what the session recorded — never read from the token.
  Why: verify runs on every form open and on a submission that may still fail validation, which must not burn the
  link. Enforced: `FormLinkTokenServiceTest`.
  A caller holding only the token reads which session to load through `inspect()` (signature, expiry, audience, no
  binding, no write) and may read whether the token was used (`isUsed()`); it still writes nothing for the token before
  `verify()` passed against the binding built from that session. Enforced: `FormSubmissionEndpointsTest`
  (`test_a_signed_link_of_another_tenant_session_or_version_moves_nothing`).
- **Every form link is accepted at most once, whatever its audience.** The submission path marks the token used
  (`consume()` with the link's audience) in the same transaction that records the submission; a Telegram link's mark
  only stops a second submission, never an opening. Why: one link is one wait of one session, and a repeat must not
  move the session twice (`adr-20261202-forms-submission-path`). Enforced: `FormLinkTokenServiceTest`,
  `FormSubmissionEndpointsTest`.

- **A form that a flow sends or a live session may wait for is never deleted.** `FormAuthoringService::delete()` asks
  `FormUsageInterface` inside its transaction and throws `FormInUseException`. Why: the flow would fail when it sends
  the form, and the session could never receive its answers. Enforced: `FlowFormUsageTest`, `FormsConsoleTest`.

- **An accepted submission is stored once, in the transaction that marks its link used, and goes with its contact
  and its form.** `form_submissions` is keyed by the submission id (`insertOrIgnore`) and has foreign keys
  `cascadeOnDelete` to `contacts` and `forms`, and none to the runtime's tables. Why: a repeat must not store twice,
  a rollback must store nothing, and contact erasure must remove the answers without a step of its own. Enforced:
  `FormSubmissionEndpointsTest`, `FormAnswersExportTest`.
- **Exported answers are read within the current tenant, through the form's assistant, and only by staff who may
  see contacts.** `FormPolicy::exportAnswers` adds `ViewContacts` to the form's own access; the CSV is written inside
  the tenant scope although it streams after the request; a text cell that a spreadsheet would read as a formula is
  prefixed with `'`. Enforced: `FormAnswersExportTest`.

## Rules

- **Forms does not depend on Flow, Messaging, Channels or Conversation.** Why: the runtime and the channels read
  forms; a dependency back would tie the storage to the runtime. Enforced: `tests/Architecture/FormsBoundariesTest.php`.
