---
id: adr-20261130-erasure-from-a-snapshot
type: adr
status: accepted
date: 2026-11-30
domains:
  - conversation
  - flow
  - contacts
paths:
  - "app/Infrastructure/Erasure/**"
  - app/Domains/Conversation/Store/Postgres/PostgresConversationEraser.php
  - app/Domains/Flow/Retention/FlowSessionEraser.php
  - "app/Console/Commands/Erasure/**"
  - config/erasure.php
  - app/Domains/Flow/Retention/AssistantFlowEraser.php
  - app/Domains/Flow/Repositories/FlowTriggerRepository.php
summary: Owner deletion stays immediate; the same transaction snapshots what the cascade loses and a segmented, leased, idempotent job on data.erasure erases messages, sessions, logs and media by equality with the snapshot; an assistant's sessions, contactless runs included, are erased (amends adr-20261118)
reviewed_at: 2026-12-10
---
# Deleting a contact, assistant or channel deletes it at once and erases its data asynchronously from a snapshot taken in the same transaction

## Context

`conversation_messages` is partitioned and has no foreign keys, so deleting a contact, assistant or channel left its
messages, their media, and (for an assistant) its sessions with `assistant_id = null` behind. Phase 2 of spec
`data-lifecycle` (owner decision 2026-11-30, task `conversation-erasure`) requires that deleting an owner erases all
of its data. The cascades on `conversations` and `flow_sessions` remove the links (thread ids, session ids) before any
asynchronous work could read them, and message volume rules out a synchronous delete in the staff request.

## Decision

- The deletion stays a hard, immediate delete in the owner's service (`ContactService::delete`,
  `StaffAssistantService::delete`, `AssistantChannelService::delete`, `DB::transaction(..., attempts: 3)`). Before
  `delete()` the service calls `OwnerErasureInterface::begin()`, which locks the owner row `FOR UPDATE`, creates a
  `data_erasures` record and snapshots into `data_erasure_targets` what the cascade is about to lose: thread ids, an
  assistant's session ids (contactless runs included), and the input-node media ids of a contact (session state,
  session history, the contact's own `attributes`). `EraseOwnerDataJob` is dispatched after commit; a rollback leaves
  neither the delete, the record nor the job.
- `EraseOwnerDataJob` (queue `data.erasure`, `low` supervisor, timeout 60 s, lease 75 s between the timeout and the
  connection's `retry_after` 90 s, unique until processing) runs steps in batches under a 40 s segment budget, saves
  step, cursor and counts on the record, and continues itself. Every batch deletes "the next rows that still match",
  selected only by equality with the owner id or snapshot ids, so a repeated batch deletes nothing. Partitions are
  never dropped or detached. A settling pass 10 minutes later repeats messages, contactless runs (contact) and media.
  `erasures:resume` (every 15 minutes) restarts idle or failed erasures up to 10 attempts; `erasures:status` lists them.
- Row deletes on `conversation_messages` go only through Conversation's port `ConversationEraserInterface`; session,
  history and log deletes go through Flow's `FlowSessionEraser`; files through `MediaService::forceDelete`, only for
  `source` conversation or input_node, not referenced by a flow definition, and not named in a surviving contact's
  `attributes`.
- **Deleting an assistant deletes all its sessions, contactless automation runs included, with their history, logs and
  input-node media.** This supersedes the part of `adr-20261118-contactless-runs-in-flow-sessions` that let a run's
  history outlive its assistant (`assistant_id` `nullOnDelete` stays as the schema's fallback, but the erasure removes
  those rows). Amended there: the Decision line "a run's history outlives its assistant" and the Consequences line
  "Conversation sessions of a deleted assistant stay with `assistant_id = null`". Owner decision at the gate
  (2026-11-30): an orphaned session keeps contact variables nobody can reach or delete; the owner confirmed this
  amendment of the accepted ADR explicitly on 2026-12-01.
- **Deleting an assistant takes its flows out of service at once and erases them** (owner decision 2026-12-01, "В
  conversation-erasure": the deleted assistant's flows belong to this erasure). In the deleting transaction
  `AssistantFlowEraser::stop()` switches every `flow_triggers` row of the assistant off, has the landlord schedule
  registry forget them after the commit, deletes its flows' webhook addresses and cancels its scheduled runs not yet
  started; the flow ids go into the snapshot. A `flows` step after `sessions` deletes those flows' triggers (and their
  run state), webhook addresses, persistent buttons, published versions and drafts, then the assistant's flow groups;
  a version a row of `FlowVersionPruner::HOLDERS` still points at (a session: `flow_sessions.flow_definition_id`
  restricts) is kept and logged by count.
  There are no global triggers: the only writer of `flow_triggers` stores the draft's assistant, so message routing
  matches only the assistant's own triggers, and a row left with `assistant_id = null` is never treated as global
  (the "preserve global triggers" note in the `flow_triggers` migration no longer describes a use). This leaves
  `adr-20261119-flow-triggers-in-definition-live-on-publish` unchanged for deleting a single flow. It **amends
  `adr-20261123-flow-schedule-trigger`** in two statements: the landlord schedule registry is also written (forgotten)
  after an assistant's deletion, and `flow_triggers` gets one more writer — the assistant's deletion switches its rows
  off (`is_active`, `next_run_at`) and its erasure deletes them, both through `FlowTriggerRepositoryInterface`
  (`stopForAssistant`, `deleteForFlows`); webhook addresses go through `FlowWebhookEndpointRepositoryInterface`. A
  published version is deleted here as `FlowVersionPruner` deletes one: as a model, and never while a row of
  `FlowVersionPruner::HOLDERS` points at it (the erased versions' persistent buttons are deleted first). Known limit: a
  subflow node of another assistant's flow that pins one of these versions (the builder does not offer another
  assistant's flows) loses it.
- A channel's erasure removes only its threads' messages and media; sessions belong to contact × assistant.
- Late writers: `appendMessage` inserts and bumps the thread in one transaction and keeps nothing when the thread is
  gone; the persist job drops an entry whose owner is gone without retry or text in logs; the fetch job discards a file
  whose message is gone.
- The coordinator lives in the seam `app/Infrastructure/Erasure` (with its own tenant tables), because Conversation
  must not depend on Flow. Owner domains depend only on `OwnerErasureInterface` and `ErasureOwner`.
- "Owners are deleted only through their services" is a PHPUnit source scan (`OwnerDeletionPathTest`), because PHPat
  checks class dependencies, not method calls.

## Alternatives

- **Erase first, delete the owner last** (an `erasing_at` column hiding the owner everywhere until the job ends):
  rejected — a half-deleted owner leaks into broadcasts, routing and lists, and every owner table needs a migration.
- **An orphan sweeper** (anti-joins over every partition, periodically): rejected — scans every partition, finds
  sessions only by guessing, and leaves data for an unbounded time.
- **Foreign keys on `conversation_messages`**: rejected by the Conversation design (partitioned, append-only table).

## Consequences

- Erasure is irreversible: only database and storage backups bring data back. Every selection must stay strict
  equality with the snapshot or owner id and keep a "neighbour survives" test.
- A contactless run that learned of a contact other than through a Core event about it is not erased (known limit).
- Data orphaned by deletions made before this decision is not touched (follow-up `conversation-erasure-orphans-cleanup`),
  including event and registered-type triggers such deletions left; schedules, webhooks and API triggers of a flow with
  no assistant already find it not live.
- A tenant that an operator package reports as stopped postpones its erasure until it is active again.

## Amendment 2026-12-10: form files

Task `forms-file-field` (spec `forms-data-collection`, phase 4; approved by the owner at its design gate, "Одобряю",
2026-12-09) adds files a contact attaches to a form's file field: media files of the new source `form`, each anchored
only by its `form_uploads` row (`adr-20261210-forms-file-answers`). Amended here: the Decision line "files through
`MediaService::forceDelete`, only for `source` conversation or input_node" now reads **conversation, input_node or
form**, under the same conditions (not referenced by a flow definition, not named in a surviving contact's
`attributes`), and one more:

- **The snapshot reads `form_uploads` before the cascade.** `form_uploads` rows go with their contact and their form
  by foreign key, so `OwnerErasure::snapshot()` takes the `media_file_id` of every row of a deleted contact (claimed or
  not) and, for a deleted assistant, of every row of the assistant's forms (`forms.assistant_id`), into the media
  targets, by equality, before `delete()`. A deleted channel adds nothing: its threads' form entries already list the
  files in their `media` column.
- **A form file still anchored is kept.** `ErasureRunner::eraseMedia` leaves a file a surviving `form_uploads` row
  points at (`anchoredByFormUploads`, as `namedByContacts` does for contact attributes). A channel's or an orphan
  thread's erasure finds a form file through the transcript entry, but the file belongs to its submission, contact and
  form, which survive; a contact's or an assistant's erasure has removed the rows by then, so it deletes the files.
- **The orphan sweep has a `form_files` phase, last.** `erasures:sweep-orphans` (`OrphanCollector`, the cleanup of
  what earlier deletions left) takes `form` files that no `form_uploads` row points at (an anti-join on
  `media_file_id`, by file id), older than one hour so an upload whose row is about to be written is never taken. It is
  a safety net behind the primary paths — the prune of unclaimed uploads, a deleted form's `DeleteFormFilesJob`, the
  owner erasure — for a file whose delete failed after its row went, not the periodic orphan sweeper rejected above.

