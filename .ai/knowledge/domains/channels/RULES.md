---
id: rule-channels
type: rule
status: active
summary: Send only via MessageSender, a messenger registers through a registrar, queues by purpose
domains:
  - channels
topics: []
load: domain
requires: []
paths:
  - "app/Domains/Channels/**"
  - "app/Domains/Messaging/**"
  - "app/Jobs/Messaging/**"
  - config/messaging.php
  - "tests/Unit/Domains/Channels/**"
  - "tests/Unit/Domains/Messaging/**"
  - "tests/Feature/Channels/**"
  - tests/Architecture/MessagingBoundariesTest.php
  - "tests/Feature/Domains/Messaging/**"
  - app/Http/Middleware/TmaAuthMiddleware.php
  - routes/tma.php
  - "tests/Feature/Tma/**"
reviewed_at: 2026-11-29
---
# Channels rules

Each entry names what enforces it. "Review only" means nothing fails automatically when it is
broken.

## Invariants

- **`MessageSender` reserves the idempotency key and applies the per-chat rate limit before
  calling the provider.** Why: provider limits are handled preventively, not after a provider
  error (`conventions/queues.md`).
- **The per-chat limit is the sending tenant's `TenantSettings::messaging_rate_limit`, read at send
  time** through the scoped `TenantMessagingRateLimit`, memoized per tenant id for the request or job;
  provisioning stores 30 in every tenant schema, and `MESSAGING_RATE_LIMIT_PER_MINUTE` is only a
  fallback outside a tenant or when the tenant's row is absent (a settings migration may not read
  config, so env cannot seed new tenants). Never capture the limit when a binding is built. Why: a worker serves many tenants, and a
  captured value leaks one tenant's limit into the others and ignores the admin's change until a
  restart. Enforced: `TenantMessagingRateLimitTest`.
- **On channel save, the Redis routing write happens before the provider webhook sync, and both
  run after commit** (`ChannelObserver`). Why: the provider must never deliver to a hash the
  registry does not know. A rotation follows the same order: `ChannelService::rotateWebhookHash` queues
  its routing swap with `DB::afterCommit` ahead of the save, so the save's provider sync runs behind it.
  Enforced: `ChannelWebhookConsistencyTest`.
- **A provider refusal never fails a channel write; the register outcome is stored on the channel, a
  deregister is best-effort** (`ChannelObserver` catches and reports, `SyncChannelWebhookJob` stores
  `webhook_status`, `ChannelWebhookSyncOutcome` notes refusals for the request). Why: a refused write
  used to leave a saved but dead channel behind a server error, and abort cascades (deactivating or
  deleting an assistant) halfway. The error text is never stored; a rotation is not rolled back on a
  refusal, because a leaked hash that stays valid is worse than a channel waiting for re-registration.
  A driver's exception must already be redacted. Enforced: `ChannelWebhookConsistencyTest`,
  `SyncChannelWebhookJobTest`, `ChannelsConsoleTest`.
- **The webhook public hash is rotated only through `ChannelService`.**
- **Rotating the webhook hash needs `Permission::RotateChannelToken` and access to the channel's
  assistant; `ManageAssistants` is not enough** (`ChannelPolicy::rotateWebhook`, admins through
  `Gate::before`; `ChannelRotationAuthorizationTest`). Why: rotation drops the old hash from routing
  at once, so deliveries fail until the provider is switched to the new URL; it is a separately
  granted, sensitive permission — `content_manager` does not have it.
- **Viewing, creating, editing and deleting channels needs `Permission::ManageChannels` and access to
  the channel's assistant; `ManageAssistants` gives no channel access** (`ChannelPolicy`,
  `ChannelPolicyTest`). Why: a channel holds the messenger's credentials, so a role can build
  assistants and flows without seeing bot tokens. `content_manager` has both permissions.

## Rules

- **Send through `MessageSenderInterface`, never through `ProviderSenderInterface` or a provider
  namespace.** Why: idempotency, rate limit and transcript live in `MessageSender`. Enforced for
  Flow only, by `tests/Architecture/MessagingBoundariesTest.php`: a provider module is any
  sub-namespace of `App\Domains\Channels` except the shared layers (`Contracts`, `DTOs`, `Enums`,
  `Models`, `Observers`, `Policies`, `Providers`, `Services`), so a new provider is covered
  automatically and a new shared layer must be added to that exclusion list.
- **Flow describes buttons through Foundation's `ButtonSet` (what a press does); a channel declares
  `ChannelCapabilities`; translation into a provider's markup lives in the provider module
  (Telegram: `TelegramReplyMarkup`). Flow never builds provider markup.** Decisions behind it:
  capabilities are declarative flags on the integration definition (`ChannelCapability`, read through
  `ChannelRegistry::capabilities()`), not marker interfaces on the sender; `CallbackDataCodec` is a Core
  concept with a 64-byte payload limit, so a button payload fits the strictest channel and a connector
  never has to know the limit; removing the buttons of a sent message is sent only to a channel that
  declares `RemoveButtons` (the editor, `FlowInlineKeyboardEditor`, decides, not the driver); the
  transcript stores `buttons` (label and action, no payload) and still reads legacy `keyboard` rows.
  Keyboard sizes are declared beside the flags as `ButtonLimits` (buttons per message, per row, label
  characters; `null` = undeclared) and only ever produce a validation warning, never a refusal or a send-time
  truncation: a limit a provider does not document (Telegram's 100 per keyboard and 8 per row are observed, not
  in the Bot API) must not break a flow. There is no payload-length limit: the codec's 64 bytes fit every channel.
  Why: a second messenger must not require Flow to learn its markup. Enforced: `TelegramReplyMarkup`
  characterization tests; the rest review only.
- **A new messenger is a new integration, not a branch.** A messenger Core ships is a built-in module: a
  provider extending `AbstractConnectorServiceProvider` that registers one `ConnectorChannel` (adapter, sender,
  registrar) through the `BuiltInChannelRegistrar`, listed in `ChannelsServiceProvider` —
  `Telegram/TelegramChannelServiceProvider.php` is the model. A messenger from outside is a connector package
  and registers through its own registrar; there is no second path. Declare its settings, public link
  and media limits with a `ChannelProfileInterface` and a `ChannelMediaLimitsInterface`, never with a
  branch on the type in the form, the rules, the presenters or the media code. Review only. *(proposed)*
- **`channels.config` holds only what the channel's profile declares, and the keys the integration
  manages survive a save.** `ChannelService::update` keeps the editable values from the request and the
  stored values of `managed` fields, drops every other key, and orders them by the schema (so an
  unchanged config does not look changed to the webhook sync). A managed value is written only through
  `ManagedChannelSettingsInterface::report()` (`ChannelManagedSettings`), for the built-in integrations and
  connectors alike: it accepts only keys that are `managed` fields of the channel type's schema, holds each value to
  the field's rules, merges under a row lock in the schema's order, and writes past the model's events, so the
  webhook is not synchronized again. A connector package never writes `channels`, and a registrar never updates
  `config` itself. A field is never secret: `config` reaches
  queued jobs. Enforced: `ChannelsConsoleTest`, `ChannelManagedSettingsTest`.
- **A channel secret never leaves the request or job that uses it.** A provider client throws
  exceptions whose text went through `SecretRedactor` and does not chain the original (a connection
  error's message carries the URL, and Telegram's URL carries the bot token); a queued job names the
  channel and loads its credentials when it runs. Foundation's `OutboundMessage` has no credential field
  (since 0.31): `MessageSender` loads the channel by `channelId` in the tenant context when it sends and
  hands it to `ProviderSenderInterface::deliver($message, $channel)`; the typing provider gets the channel the
  same way, and a connector's media services already did. A missing channel is
  `ChannelNotFoundException`, thrown before any volume is spent. Rejected: hiding the field from
  serialization (implicit, one forgotten override leaks again), a Foundation credentials-lookup contract the
  sender calls itself (every sender must remember it, and it runs tenant lookups inside a connector), and a
  separate credentials DTO (a second way beside `ChannelInterface`). Only a synchronous deregister carries a snapshot,
  because a deleted row cannot be loaded. Why: exception text and job payloads end up in logs,
  `jobs` and `failed_jobs`. Enforced: `TelegramBotApiClientRedactionTest`,
  `SyncChannelWebhookJobCredentialsTest`, `MessageSenderTest`.
- **A Mini App request is let through only on initData that verifies against an active Telegram channel of
  the request's tenant, in every environment.** There is no local or testing bypass, and every refusal is the
  same 401 that never says which check failed; the header is never logged or echoed. The data-check-string is
  every received field except `hash` — `signature` stays in, since Telegram's page says "all received fields"
  and only its third-party Ed25519 check drops it. `auth_date` older than 24 hours or more than 60 seconds ahead
  is refused (code constants, not a setting: the signed link token of `forms-data-collection` narrows it). A
  repeated key, a decoded line feed in a key or value, or an `=` in a key is refused: each lets a holder of
  genuine initData regroup its fields into the same signed string and drop `user` or `start_param`. Parsing does
  not use `parse_str`, which rewrites keys. Why: the Mini App API is reachable by anyone with the link; the bot
  token is the only secret behind it. Enforced: `TelegramInitDataValidatorTest` (a vector computed outside PHP),
  `TmaRoutesTest`, `StoppedTenantRequestTest`.
- **Pick the queue by purpose:** replies in an active dialogue `messaging.transactional`,
  broadcasts `messaging.broadcast`, service and lifecycle work `messaging.system`. Source:
  `conventions/queues.md`.
