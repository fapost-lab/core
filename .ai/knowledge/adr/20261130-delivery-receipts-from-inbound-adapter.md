---
id: adr-20261130-delivery-receipts-from-inbound-adapter
type: adr
status: accepted
date: 2026-11-30
domains:
  - conversation
  - channels
paths:
  - app/Domains/Webhook/Jobs/IncomingMessageJob.php
  - app/Domains/Conversation/Enums/DeliveryStatus.php
  - app/Domains/Conversation/Store/Postgres/PostgresConversationStore.php
summary: A connector reports delivery receipts through the optional inbound-adapter interface ReportsDeliveryReceiptsInterface (Foundation 0.51); Core applies them per channel, outbound only, forward only (failed only over queued/sent), unknown ids and early receipts dropped
reviewed_at: 2026-11-30
---
# A connector reports delivery receipts through an optional interface on its inbound adapter, and Core applies them forward only, per channel

## Context

`ConversationLoggerInterface::updateDeliveryStatus()` and its job existed with no producer: Core's only built-in channel,
Telegram, has no delivery receipts, and receipt-capable channels (WhatsApp and the like) are connector packages, which
may depend on `fapost/foundation` only (`adr-20261016-connector-package-type`). Foundation had no way for a connector to
report a receipt. The store's update matched a provider message id across the whole tenant schema, while some
providers number messages per chat, and nothing kept a late `sent` from overwriting `read`.

## Decision

- Foundation 0.51 adds `Channel\ReportsDeliveryReceiptsInterface` (`deliveryReceipts(array $payload): list<DeliveryReceipt>`),
  `Messaging\DeliveryReceipt` and `Messaging\DeliveryReceiptStatus` (sent, delivered, read, failed), all experimental.
  It is an optional capability of the inbound adapter, a pure function over the webhook body like `normalize()`.
- `IncomingMessageJob` calls it, when the adapter implements it, after resolving the adapter and before `normalize()`,
  and passes each receipt to `updateDeliveryStatus(channelId, providerMessageId, status)`. A throw while reading
  receipts is logged and swallowed: a receipt never stops a message in the same body or retries the job. A body that
  carries only receipts still makes `normalize()` throw `InboundEventIgnoredException`.
- The store applies a receipt as one conditional UPDATE on `channel_id`, `provider_message_id`, `direction = outbound`
  and the allowed previous statuses (`DeliveryStatus::precededBy()`): `queued < sent < delivered < read`; `failed` only
  over `queued`/`sent`, and terminal. An unknown id changes nothing.
- The provider message id must be unique within the channel; a provider that numbers messages per chat composes
  `<chat>:<message>` in its sender and its receipts alike (Foundation 0.51.1 documents it).
- A receipt that arrives before `PersistConversationMessageJob` wrote the outbound row is dropped; no retry.

## Alternatives

- An exception subclass of `InboundEventIgnoredException` carrying the receipts: control flow by exception, and a body
  with both a message and receipts cannot be expressed.
- A reporter service Core binds and the adapter injects: the adapter does not know its channel id, and on an older Core
  building the adapter fails. The optional interface is simply ignored by an older Core.
- A connector resolving Core's logger from the container by class name: breaks the connector ADR.
- `failed` over anything but `read`: a message the contact already received would show as failed; the cautious choice
  keeps a delivered or read message as it is.
- Delaying and retrying a receipt whose row is not written yet: the persist job is normally first on the same queue,
  and a retry loop costs more than the rare lost early `sent`.

## Consequences

- The inbox shows real delivery state for any connector that implements the interface; Telegram stays at `sent`.
- New inbound capabilities of a connector can follow the same pattern: an optional interface Core checks with
  `instanceof`, additive for both older Core and older connectors.
- The order of statuses lives in `DeliveryStatus::precededBy()`; a new status must take its place there.
