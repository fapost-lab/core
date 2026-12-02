---
id: rule-conversation
type: rule
status: active
summary: Dedup per idempotency key, logger never throws, staff ownership blocks flows, no FK on messages
domains:
  - conversation
topics: []
load: domain
requires: []
paths:
  - "app/Domains/Conversation/**"
  - config/conversation.php
  - "database/migrations/tenant/*conversation*"
  - "tests/*/Domains/Conversation/**"
reviewed_at: 2026-11-30
---
# Conversation rules

Each entry names what enforces it. "Review only" means nothing fails automatically when it is
broken.

## Invariants

- **A transcript message is stored once** per `(conversation_id, direction, idempotency_key)`: an
  explicit check plus a unique index that includes `created_at`, the partition key. Enforced:
  `PostgresConversationStore`, `PostgresConversationStoreTest`.
- **Thread creation is race-safe** (`createOrFirst`).
- **The logger never throws to its caller.** Why: a transcript failure must not break message
  delivery or flow execution. Enforced: `ConversationLogger`.
- **A staff-owned thread stops inbound routing before flow execution** (`MessageRouter`).
- **Only the holder of a thread replies, finishes or transfers it, checked as a query in the service, not a
  policy** (`ConversationInbox`, `ConversationOwnership`): `Gate::before` would let an admin through any
  policy, so an admin seizes the thread first. The reply re-checks the holder with a fresh query after its
  reservation, before anything is uploaded or sent. Finishing clears the operator and `queued_at`.
  Enforced: `ConversationsConsoleTest`, `ConversationOwnershipTest`.
- **Every ownership change is one conditional UPDATE** on the expected state or holder (take over from
  `bot`/`queued`, finish/transfer by the holder, seize from the holder the admin saw): two operators at once
  never both win. Enforced: `ConversationOwnershipTest`.
- **An operator's bell holds at most one unread message notification per thread** (`ConversationOperatorNotifier`),
  and the notifier never throws to the transcript job or the operator's action. Enforced:
  `ConversationOperatorNotificationTest`.
- **A `queued` thread stops inbound routing exactly as a `staff` one** (`isHandledByStaff`, `MessageRouter`).
  The one exception is a press of an operator request's cancel button (reserved id), which `MessageRouter`
  recognises under the lock before that check, uses to cancel the request and drops.
- **An operator request lives on its thread and changes only under a row lock, by one conditional UPDATE** on
  the handling and `operator_request_id`, never on a JSON field; the JSON body (`operator_request`) is
  rewritten whole from the locked row. Taking over a `queued` thread accepts its pending request, finishing
  returns an accepted one, cancel and timeout send a pending one back to the bot. Why: the flow session that
  asked may die while an operator holds the thread (`adr-20261111-operator-request-on-thread`). Enforced:
  `OperatorRequestsTest`.
- **A delivery status only moves forward, within its channel, on outbound rows.** `queued < sent < delivered < read`;
  `failed` applies only over `queued`/`sent` and is terminal; a receipt for an unknown provider message id (or one that
  arrives before the outbound row is written) changes nothing. One conditional UPDATE on `channel_id`,
  `provider_message_id`, `direction` and the allowed previous statuses (`DeliveryStatus::precededBy()`), so concurrent
  receipts cannot move a status back. Enforced: `PostgresConversationStoreTest`.
- **Conversation does not depend on Flow.** What Flow must do after a request changes state reaches it only
  through `OperatorRequestStateChanged`, dispatched after commit. Enforced: `ConversationBoundariesTest`
  (PHPat; also covers `App\Jobs\Flow` and `App\Infrastructure\Flow`).
- **Every notification about an operator request is dimmed once the request stops waiting** (marked read and
  rendered again with the outcome, the acceptor's own included), so no bell calls into a taken thread and the
  "one unread per thread" rule does not hold back the acceptor's message notifications. Request recipients and
  the holder of a message notification are re-checked for access to the thread's assistant
  (`ConversationOperators`). Enforced: `ConversationOperatorNotificationTest`.
- **Reading and answering a thread needs access to its assistant** (`ConversationPolicy::view` / `reply`:
  admin or assigned), on top of `ViewConversations` / `ReplyConversations`; a transfer target needs both
  permissions and that access. Enforced: `ConversationResourceAuthorizationTest`, `OperatorHandoffTest`.

## Rules

- **Write to the transcript only through `ConversationLoggerInterface` with a capture.** Never
  insert into `conversation_messages` directly. Review only. *(proposed)*
- **Keep storage-specific code behind `ConversationStoreInterface`.** New read features should
  not add direct `ConversationMessage` queries; `ConversationInbox::transcript` (the console inbox) is the existing
  exception. Review only. *(proposed)*
- **Free text reaches the store only through `MessageRedaction`, in `PersistConversationMessageJob` after the tenant's
  logging check.** A redactor may change only `RedactableContent` (text, payload); ids, time, direction and media are
  carried over so dedup and partitioning hold. It fails closed: an exception fails the job, never a raw write. Why the
  job and not the logger: the job runs in the entry's own tenant, and the logger's never-throws rule would turn a
  redactor failure into a silent drop. Enforced: `PersistConversationMessageRedactionTest`,
  `MessageLogEntryWithContentTest`.
- **`conversation_messages` has no foreign key** (the table is partitioned), so the cascade of a deleted contact,
  assistant or channel leaves its messages behind. Erasure removes them explicitly: row `DELETE`s on this table happen
  only through `ConversationEraserInterface` (`PostgresConversationEraser`), in batches selected by the contact id or
  snapshot thread ids, never by dropping a partition (`adr-20261130-erasure-from-a-snapshot`). The store keeps nothing
  of a message whose thread is gone (`appendMessage` returns null). Enforced: `PostgresConversationEraserTest`,
  `ContactErasureTest`, `LateWritersTest`, `ErasurePgsqlTest` (group `pgsql`).
- **Retention drops whole monthly partitions of the current tenant schema only.** Never row
  `DELETE`s; threads (`conversations`) and media are not touched; the partition listing is
  filtered to `current_schema()` because every tenant schema has identically named partitions.
  Retention is one value for the whole installation: the platform setting `conversation.retention_days`
  (`PartitionRetention::SETTING`, 0–3650, 0 = keep forever), read by `conversations:prune` at run time through
  `PlatformSettingsReaderInterface`; `CONVERSATION_RETENTION_DAYS` is only its default. Why not per tenant:
  dropping is irreversible and storage volume is the operator's concern; a per-tenant value capped by the
  platform would be a new feature, and plan limits belong to the operator package. Enforced:
  `PartitionRetentionTest`, `PruneConversationMessagesCommandTest`, `PruneConversationRetentionSettingTest`,
  `ConversationPartitionManagerPgsqlTest` (real PostgreSQL, group `pgsql`).
- **Whether a tenant keeps a transcript and downloads inbound media is that tenant's setting, read at run
  time through `ConversationSettings`.** `TenantSettings::conversation_logging` / `conversation_media_fetch`
  are nullable: null (what the settings migration stores) means the install default from
  `CONVERSATION_LOGGING` / `CONVERSATION_MEDIA_FETCH`, so an upgrade changes nothing until a tenant admin saves
  Tenant settings. `ConversationSettings` is scoped, memoized per tenant id and reads a fresh `TenantSettings`
  (a tenant switch hides the scoped one). The logger skips the dispatch only when the context's tenant is the
  entry's; `PersistConversationMessageJob` decides inside `runForTenant()`, which is the authoritative check.
  Known edge: with the log off, a new inbound message on a thread an operator still holds is dropped by
  `MessageRouter` (`staff_handled`) and not written, so nobody sees it; the screen tells the admin to return
  held threads to the bot first. Enforced: `ConversationSettingsTest` (two tenants on pgsql),
  `ConversationLoggerTest`, `PersistConversationMessageJobSettingsTest`, `AdminTenantSettingsConsoleTest`.
