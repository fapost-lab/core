---
id: domain-conversation
type: domain
status: active
summary: Append-only transcript, capture-to-store write path, bot vs staff ownership, inbox
domains:
  - conversation
topics: []
load: domain
paths:
  - "app/Domains/Conversation/**"
  - config/conversation.php
  - "database/migrations/tenant/*conversation*"
  - "tests/*/Domains/Conversation/**"
reviewed_at: 2026-12-09
---
# Conversation

## Responsibility

Conversation keeps an append-only transcript of every inbound and outbound message, grouped into
threads, and owns who answers a thread: the bot or a staff operator (operator takeover). It also
provides operator replies and the staff inbox.

## Write path

Whether anything is written, and whether inbound media is fetched, is the tenant's setting
(`TenantSettings::conversation_logging` / `conversation_media_fetch`, null = the env default), read at
run time through the scoped `Settings/ConversationSettings`; the persist job is the authoritative check.

Capture sites build a `MessageLogEntry` through `ConversationCaptureFactory` and hand it to
`ConversationLoggerInterface`. The logger queues `PersistConversationMessageJob`
(`messaging.logging`), which writes through `ConversationStoreInterface`
(`ensureConversation`, `appendMessage`, `updateMessageMedia`, `updateStatus`) and, for inbound media,
dispatches `FetchConversationMediaJob`. Before the store, inside the tenant switch, the job runs the message's text and payload
through `Services/MessageRedaction`: every redactor tagged `MessageRedactorInterface::TAG`
(`conversation.message_redactors`), in registration order; none is registered by default (no-op). Redaction is for
the stored transcript only (row and `last_message_preview`), never what is sent. A redactor that throws fails the
job, so nothing is stored raw; the raw entry still sits in the queue payload and `failed_jobs`, and media descriptors
(`file_name`) are not redacted. The contract is Core-internal, for an install's own service provider: a package
cannot implement it until it moves to Foundation (ARCHITECTURE: extensions depend only on contracts). One masking
happens earlier, at capture: `forOutbound()` stores `metadata['transcript_text']` instead of the sent text when the
sender supplies it. Only `FlowMessageSender` sets it, computed by Core (never from a node's config), to mask a hosted
form link's token (`FormLinkUrls::redact()`), so the token reaches neither the queue payload nor the row; the redactor
chain still runs over that copy. The capture sites are Webhook's `IncomingMessageJob`,
`MessageSender` (`app/Domains/Messaging/MessageSender.php`, Messaging — not Channels), Flow's
`FlowMessageSender`, `ConversationReplyService` and Flow's `FormSubmissionTranscript` (an accepted form submission:
one inbound `system` entry of content type `form`, built by `ConversationCaptureFactory::forFormSubmission()`, keyed
`form_submission:{id}`, answers with labels in the contact's language in the payload). Inbound is logged before
routing, outbound after the delivery result.
Delivery receipts: Webhook's `IncomingMessageJob` passes each receipt a connector's inbound adapter reports
(`ReportsDeliveryReceiptsInterface`) to `ConversationLogger::updateDeliveryStatus(channelId, providerMessageId, status)`,
which queues `UpdateConversationDeliveryStatusJob`; the store applies it as one conditional UPDATE within the channel,
on outbound rows only, forward only (`DeliveryStatus::precededBy()`). Telegram has no receipts, so its messages stay
`sent` (`adr-20261130-delivery-receipts-from-inbound-adapter`).

## Storage port

Only the write side is behind a port. `ConversationStoreInterface` has one implementation,
`Store/Postgres/PostgresConversationStore` (with `ConversationPartitionManager`), chosen by `config('conversation.driver')` (any other value
throws). Reads — the console inbox (`ConversationInbox`), ownership, operator replies — use the Eloquent
models directly, and no read-side interface exists. The store's `ensureConversation` creates the
Postgres `conversations` row that ownership, the inbox and unread counts depend on. *(inferred:
a second storage backend would still need that row in Postgres)* There is no ClickHouse store, and a
second backend would need a read port first.

`conversation_messages` is a range-partitioned table with no foreign keys, so messages survive the
deletion of the contact, assistant or channel (the `conversations` row cascades). Monthly partitions
(UTC months) are created ahead of writes by the daily `conversations:create-partition`
(`app/Console/Commands/CreateConversationMessagePartitionsCommand.php`: the current and the next month in every active
tenant schema, idempotent); the store's `ensureMonthlyPartition` on every write stays as the safety net for a schema the
command has not reached yet. Retention is the daily command
`conversations:prune` (`app/Console/Commands/PruneConversationMessagesCommand.php`): when the
platform setting `conversation.retention_days` (default from env `CONVERSATION_RETENTION_DAYS`, one
value per install, 0 = keep forever) is positive, it drops, per active tenant schema, the monthly partitions that lie wholly older than the
cutoff (`Retention/PartitionRetention`), so a message lives retention to retention + ~31 days. Each drop runs under `lock_timeout` 5s
(`Shared/Infrastructure/PostgresMonthlyPartitions`); on a timeout the tenant is marked ✘ and the next run retries. Threads
and media are not touched. The dedup index
`conversation_messages_idem_unique` includes `created_at`, the partition key.

## Takeover

`ConversationOwnershipInterface` (`ConversationOwnership`) holds who handles a thread — `bot`, `queued`
or `staff` (see the glossary). `takeOver()`, `finish()`, `transfer()` and `seize()` are each one
conditional UPDATE on the expected current state or holder, so the database decides a race.
`isHandledByStaff()` (true for `queued` and `staff`) is read by Flow's `MessageRouter` on every inbound
message. Operators reply through `ConversationReplyService`; `ConversationInbox` checks the holder and the
transfer target. Flow's `request_operator` node sets `queued` through `OperatorRequestsInterface` (`Services/OperatorRequests`):
the request is recorded on the thread (`operator_request_id` + JSON `operator_request`), creating the thread when
the transcript job has not yet, and refused when the tenant keeps no conversation log. `takeOver()` accepts a
pending request and `finish()` returns an accepted one; cancel (button or a command ending the session) and the
timeout send a pending one back to the bot. Each outcome is announced as `Events/OperatorRequestStateChanged`
after commit: `Listeners/DimOperatorRequestNotifications` dims the request notifications, and Flow continues the
contact's side (`adr-20261111-operator-request-on-thread`). `Jobs/NotifyOperatorRequestJob` (`messaging.system`,
once per request) tells the node's recipients, narrowed by `Services/ConversationOperators` to those who may take
the assistant's threads (administrators as the fallback), in the bell and optionally by email.

`Notifications/ConversationOperatorNotifier` puts an operator's threads in their bell, in-app only: a contact's message
in a thread they hold (from `PersistConversationMessageJob`, inbound and newly recorded only), a thread transferred to
them, a thread an administrator seized from them, each linking to the thread by path and rendered again in the page's
language. A message adds nothing while any notification about that thread is still unread for the holder (checked and
written under a per-thread cache lock; a worker that loses the lock skips). It never throws: a failure is reported and
neither the transcript job nor the transfer or seizure fails. The side menu counts `queued` threads beside the unread
ones (`ConversationInbox::queuedCount`).

## Boundaries

- Bindings (all `scoped`): logger, store, ownership, reply service
  (`Providers/ConversationServiceProvider.php`).
- Depends on Tenancy, Media (ingestor, dispatcher, `MediaFile`), the `Channel` model, Contact's
  `Contact` and `ChannelContact`, and Staff.
- Consumers: Webhook and Messaging's `MessageSender` (capture and logger); Flow's `MessageRouter`,
  which checks staff ownership on every inbound message and cancels operator requests on a cancel-button press;
  Flow's `request_operator` node, `GlobalCommandExecutor` and the operator-request jobs (`OperatorRequestsInterface`,
  `OperatorRequestStateChanged`); Contact and Broadcasting (the
  `MessageOrigin` enum only).

## Entry points

- `Services/ConversationLogger.php`, `Capture/`, `Store/Postgres/PostgresConversationStore.php`.
- Jobs on `messaging.logging`: `PersistConversationMessageJob`, `FetchConversationMediaJob`,
  `UpdateConversationDeliveryStatusJob`.
- Console UI: `app/Http/Controllers/Console/ConversationController.php` over
  `Services/ConversationInbox.php` (list and unread count shared with the shell badge, transcript,
  take over / finish / transfer / seize, a reply sent once per `request_id`); live updates through
  `Live/ConversationActivityNotifier` on the private channel
  `tenant.{tenant}.assistant.{assistant}.conversations`, announced from `PersistConversationMessageJob`,
  inbox writes and `UpdateConversationDeliveryStatusJob` (only when a receipt moved a status: `updateStatus` returns
  the moved message's assistant id, from the same guarded UPDATE with `RETURNING`). The thread page reloads the whole
  message window, so polling picks up a moved status as well; the client's trailing reload outlasts the notifier's
  throttle, so a receipt right after the message's own announcement is not lost.
