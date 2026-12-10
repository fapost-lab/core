---
id: rule-tenancy
type: rule
status: active
summary: Fail-fast tenant context, always-restoring switches, landlord access only inside Tenancy
domains:
  - tenancy
topics: []
load: domain
requires: []
paths:
  - "app/Domains/Tenancy/**"
  - app/Providers/DomainServiceProvider.php
  - app/Http/Middleware/TenancyMiddleware.php
  - "database/migrations/landlord/**"
  - config/tenancy.php
  - "tests/Unit/Domains/Tenancy/**"
  - "tests/Feature/Tenancy/**"
  - "tests/Feature/Domains/Tenancy/**"
  - tests/Unit/Architecture/WebhookArchitectureTest.php
  - app/Http/Middleware/ResolveTenantContext.php
  - app/Http/Middleware/RefuseWritesWhenTenantStopped.php
  - tests/Unit/Architecture/RuntimeJobAccessModeTest.php
  - app/Http/Middleware/OnlyOnPlatformHosts.php
  - config/trustedproxy.php
  - config/horizon.php
  - app/Providers/HorizonServiceProvider.php
  - docker/compose.yaml
  - "tests/Feature/Http/**"
  - tests/Unit/Domains/Tenancy/TenantSettingsCacheIsolationTest.php
  - app/Domains/Staff/Services/CoreOperatorAccess.php
  - app/Providers/StaffServiceProvider.php
  - tests/Feature/Staff/CoreOperatorAccessTest.php
  - tests/Feature/Staff/HorizonOperatorAccessTest.php
  - tests/Architecture/OperatorAccessBoundaryTest.php
  - "app/Infrastructure/DataExport/**"
reviewed_at: 2026-12-10
---
# Tenancy rules

Each entry names what enforces it. "Review only" means nothing fails automatically when it is
broken.

## Invariants

- **A missing tenant context fails fast.** `TenantContext::get()` throws
  `TenantNotResolvedException`; there is no default-tenant fallback in the context itself.
  Enforced: code, `TenantContextTest`.
- **The tenant is resolved before the session starts.** Session, password-reset and activation
  tables live in tenant schemas, so a request must be in its tenant before `StartSession`:
  `ResolveTenantContext` is first in `web`, and `TenancyMiddleware` is prepended to the
  middleware priority list before `EncryptCookies`. Why: with the database session driver a
  session read outside the tenant fails or reads another schema. Enforced:
  `TenantMiddlewareOrderTest`.
- **In `host` mode only `<slug>.<base_domain>` reaches a tenant.** The base domain runs with no
  tenant, and neither does a declared platform subdomain (`tenancy.platform_subdomains`, filled by
  an operator package): it runs with no tenant like the base domain, the console answers 404 there,
  and its label is reserved as a slug. Any other host, an unknown, inactive or reserved slug is a
  404, and the default-slug exemption from the reserved list applies only in `single` mode. One
  exception: a tenant's former slug (`tenant_slug_aliases`) answers GET/HEAD with a 302 to the new
  host while `redirect_until` is ahead and the tenant is Active (`TenantSlugMovedException`,
  rendered before the generic not-found; it is deliberately not a `TenantNotFoundException`
  subclass because Pint's `final_class`); other methods and expired aliases are 404.
  A refusal raised by the request host (`HostTenantResolver`, `forRequestHost()`, `fromRequestHost`) is
  logged at `info` and never reported to the error tracker: anyone can send any subdomain, and scanners
  trying `www`/`mail`/`api` filled it with issues that said nothing about the installation. A tenant lost
  anywhere else (a queued job, a console command, `single` mode) is still reported.
  Enforced: `RequestHostClassifierTest`, `HostTenantResolverTest`, `HostResolutionTest`,
  `ConsoleHostModeTest::test_the_base_domain_foreign_hosts_and_platform_subdomains_answer_404`,
  `TenantSlugPolicyTest::test_platform_subdomains_are_reserved`.
- **In `host` mode the console's only host boundary is `TenancyMiddleware`.** The console's routes
  are registered without a domain (`TenantHost::panelDomain()` is `null`), so `/admin` and `/assistant`
  match on every host; `tenant` in the console's middleware stacks (`admin`, `console`, the sign-in
  group) is what turns the base domain and foreign hosts into 404. Never remove it or move it after
  the session stack. URLs built inside a request follow the current host; URLs built
  outside one (mail, queued jobs) must name the tenant host explicitly — through
  `TenantHost::urlFor()`, as the staff activation mail does. Enforced: `ConsoleHostModeTest`,
  `ConsoleRoutesArchitectureTest` (every route under `admin/`, `assistant/`, `console/`),
  `TenantMiddlewareOrderTest`, `ActivationHostModeTest`.
- **`host` mode needs a session that works with no tenant, and host-only cookies.** Platform pages run
  `StartSession` with no tenant, so `SESSION_DRIVER=database` (a tenant-schema table) is refused, and a
  `SESSION_DOMAIN` that spans subdomains would hand one tenant's cookie to the others. A web process refuses to
  boot with either (`HostModeDeploymentCheck`, called from `DomainServiceProvider`); console and queue processes
  boot anyway so `config:clear` still works. An ingress host (`WEBHOOK_BASE_URL`, gateway URL) outside the base
  domain only warns (`php artisan about`): TrustHosts would answer it 400. Enforced: `HostModeDeploymentCheckTest`,
  `HostModeBootTest`.
- **Horizon is never served on a tenant host.** `OnlyOnPlatformHosts` is first in its route middleware
  (`config/horizon.php`) and answers 404 on a tenant host in `host` mode. Platform hosts carry no tenant sign-in.
  Telescope is not Core's: it comes with `fapost/monitoring`, whose routes take the host guard from the operator layer
  (`monitoring.middleware`) and are closed by the contract below regardless. Who may open Horizon (and the monitoring package's screens) is decided by `Fapost\Foundation\Operator\Contracts\OperatorAccessInterface`
  (`viewHorizon` asks it for `OperatorSurface::Horizon`). Core's default (`CoreOperatorAccess`): `single` mode, a signed-in
  active user holding `Permission::ViewOperatorScreens`, never the platform support user; `host` mode, nobody, tenant
  admins included, until an operator layer rebinds the contract (SaaS today redefines the `viewHorizon` gate itself; its bridge moves to the contract in a later task). The administrators' `Gate::before` bypass skips
  `CoreOperatorAccess::GATE_ABILITIES`, so the contract alone decides. Enforced: `PlatformHostOnlySurfacesTest`,
  `HorizonOperatorAccessTest`, `CoreOperatorAccessTest`, `OperatorAccessBoundaryTest`.
  Deferred on purpose: an "owner" role and a split of installer-time from runtime settings. When they come, only the
  Core default changes (who holds the permission); the contract stays.
- **Forwarded headers are believed only from `trustedproxy.proxies` (`TRUSTED_PROXIES`), and never the host.**
  `bootstrap/app.php` trusts `X-Forwarded-For` and `-Proto`; the host and port are not (the host
  selects the tenant, TrustHosts runs before TrustProxies, and no proxy of ours sets a port). Empty trusts nobody; the bundled Compose defaults to its pinned Caddy address, not
  a range. Per-IP limits (sign-up) depend on this. Enforced: `TrustedProxiesTest`.
- **A tenant switch always restores.** `runForTenant()` restores the connection, resets the
  context, runs restore hooks and context-hook exits and points the permission registrar back at the outer cache key even
  when the database restore itself throws. A context hook (`registerContextHook`) snapshots what it owns
  before the switch and returns the closure that puts it back on exit, in reverse order; the assistant uses it so a
  nested switch hides the outer assistant and gives it back (`TenantSwitcherTest`). `CoreBootstrap`'s restore hook
  still drops the outer request's memo, which costs one extra load and is known. A restore without a matching switch throws `ConnectionStackEmptyException`.
  Why: a Horizon worker that keeps the previous tenant's schema serves the next job from the
  wrong tenant. Enforced: `TenantSwitcherTest`, `TenantDatabaseManagerTest`.
- **Each tenant's permissions are cached under a key of its own.** On every switch
  `TenantSwitcher` sets the spatie registrar's `cacheKey` to `<permission.cache.key>.tenant.<id>`
  and drops the collection loaded in memory; on restore it returns to the outer tenant's key, or
  the platform key. The cache store is never flushed on a switch. Why: the registrar is a
  worker-wide singleton and the cache store is shared by every worker, so one global key served
  one tenant's roles and permissions to another's requests. Limits: an entry lives until
  `permission.cache.expiration_time` (24h), so a change made outside Eloquent's events — raw SQL,
  a restored schema under the same tenant id — stays invisible until then; flush that tenant's key. The
  exception is a migration: `TenantDatabaseManager::runMigrations()` forgets the active tenant's permission and
  settings keys when it ends (also after a failed run), through `TenantOwnCacheForgetter`; the migrations
  themselves never touch the cache.
  `permission:cache-reset` clears only the platform key, not the tenants'. Role writes flush the
  key once more after their transaction commits (`RoleWriterService`), so a load racing the commit
  cannot cache the old grants. Enforced: `TenantSwitcherTest`, `TenantMigrationCacheResetTest`.
- **Each tenant's settings are cached under a key of its own, and a switch never carries the
  loaded settings across.** `DomainServiceProvider` registers spatie's
  `SettingsCache::resolvePrefixUsing()`: every key becomes `tenant.<id>.settings.<class>`, or
  `landlord.settings.<class>` with no tenant (never an empty prefix). The resolver reads the scoped
  tenant context on each call and holds nothing, so it is worker-safe although spatie stores it
  statically. A `TenantSwitcher` context hook hides the `TenantSettings` instance the container
  built (tracked by the scoped `BuiltTenantSettings`) for the length of the switch and puts it back on
  exit, and forgets spatie's scoped `SettingsMapper` (its per-class config remembers the cache flag
  and locked properties) on both sides, so each side resolves them afresh for its own tenant. An
  instance bound with `instance()` — a test's `TenantSettings::fake()` — is left bound through the
  switch. Why: the cache store is
  shared by every tenant and worker, and the class-only key spatie builds served one tenant's
  settings to another once `SETTINGS_CACHE_ENABLED` was on; a sync job or nested switch reused the
  outer tenant's instance even without the cache. Limits: `settings:clear-cache` clears only the
  keys of the context it runs in; a write that bypasses `save()` (raw SQL; a settings migration is covered by
  `runMigrations()`) does not invalidate the tenant's entry and the TTL is unset, so clear that tenant's key; a service
  that took `TenantSettings` in its constructor before a switch (`FlowOrchestrator`, `DropPolicy`,
  `GlobalCommandExecutor`) keeps that instance — resolve it inside the switch. The hook needs
  spatie/laravel-settings ^3.9. Enforced: `TenantSettingsCacheIsolationTest`.
- **Schema names are validated before they reach SQL** (`^[a-z][a-z0-9_]*$`, in
  `TenantDatabaseManager`). Why: the name is interpolated into `SET search_path`.
- **Two slugs never map to one physical schema.** The schema name is derived only by
  `TenantSlugPolicy::schemaNameFor()` (`tenant_` + slug with `-` → `_`); the policy caps a slug at
  56 characters and rejects `--`, and `TenantDatabaseManager::createSchema()` / `schemaExists()`
  refuse any name over PostgreSQL's 63-byte identifier limit. Why: PostgreSQL truncates longer
  identifiers silently and the derivation collapses separator runs, so either would let a new
  tenant's admin land in another tenant's schema. `dropSchema()` deliberately skips the length
  check so a legacy long name can still be removed. `config('tenancy.schema_prefix')` is not read:
  the prefix is fixed in `TenantSlugPolicy::SCHEMA_PREFIX`, and the 56-character cap depends on it.
  Enforced: `TenantSlugPolicyTest`, `TenantDatabaseManagerTest`, `TenantProvisioningServiceTest`.
- **Schema DDL runs on the tenant connection** (`config('tenancy.tenant_connection')`):
  `createSchema()`, `schemaExists()` and `dropSchema()` in `TenantDatabaseManager`. Why: `landlord`
  may point at another database (`LANDLORD_DB_DATABASE`), and a schema created there is invisible
  to tenant migrations and queries. Enforced: `TenantDatabaseManagerTest`.
- **An aborted transaction does not drop the connection to `public`.** `TenantPostgresConnection`
  re-applies `search_path` after a rollback. Enforced: `TenantDatabaseManagerTest`.
- **A tenant stays `pending` until provisioning completes, and provisioning resumes by id.**
  `reserve` inserts a Pending row with no schema (unique `slug`, `schema_name`, `reservation_key`;
  the same key returns the same tenant); `provisionReserved` takes a lease on the row (a conditional
  UPDATE, `tenancy.provisioning.lease_seconds`, default 900, at least 60), and every later write —
  schema claim, lease renewal, failure mark, activation — is conditioned on the lease end it read, so
  a run that lost its lease changes nothing. The schema claim marker is written before
  `CREATE SCHEMA`; a schema without this row's marker is never adopted (`Conflict`). The tenant turns
  `active` only after its first admin and the webhook warm-up. A failure leaves the row Pending with
  `<step>: <exception class>`; messages and bindings (a password hash may be among them) go nowhere
  but the exception chain. `release` is one conditional DELETE, refused once a schema is claimed or a
  lease is live. Pending is never served (host and config resolvers require Active) and console
  iterations skip it. Why: a half-provisioned tenant must not accept traffic, and a killed worker
  must not orphan a slug or a schema. Enforced: `CoreTenantReservationsTest`,
  `ResumableProvisioningTest`, `PostgresProvisioningTest` (pgsql), `CreateFirstAdminIdempotencyTest`.
- **A slug changes only through `TenantRenamerInterface`, and a former slug is its tenant's forever.**
  `schema_name` is set once at provisioning and never derived from the slug again, so a rename is
  one conditional UPDATE of `tenants.slug` plus a `tenant_slug_aliases` row, in one landlord
  transaction. A former slug stays reserved for that tenant permanently (`check()`/`reserve()`
  answer Taken), until the tenant itself is removed: its aliases go with it and the slugs are free; only its redirect window ends (platform setting `tenancy.rename.redirect_days`, default `TENANCY_RENAME_REDIRECT_DAYS`, 30). Every
  slug claim — rename and `reserveSlug` — takes the same `pg_advisory_xact_lock` on pgsql, and
  `reserve()` re-reads its reservation key after taking it. Rename is refused for Pending tenants
  and outside host mode. Enforced: `CoreTenantRenamerTest`, `HostResolutionTest`,
  `PostgresRenameTest` (pgsql), `CoreTenantReservationsTest`.
- **`TenantReservationInterface` is Core's alone, bound with a plain `bind`.** Core never calls it;
  only an operator package does. Without a package nothing changes.
- **The landlord table is the source of truth for the webhook registry; Redis is a cache.**
  Anything in Redis can be rebuilt by `WebhookRegistryHealthChecker`.
- **The schedule registry is derived; the tenant's `flow_triggers` is the truth.** `flow_schedule_registry` is read and
  written only by `LandlordFlowScheduleRegistry` (`FlowScheduleRegistryInterface`), has no foreign key, is written after
  the tenant's commit, rebuilt hourly from the tenants (a rebuild leaves the rows written after it read the tenant), and
  its rows go with a decommissioned tenant
  (`adr-20261123-flow-schedule-trigger`). Enforced: `FireScheduledTriggersCommandTest`, `CoreTenantDecommissionerTest`.

- **Core's default for an operator-replaceable contract is bound with `bindIf`.** Package service
  providers register before application providers, so a plain `bind` in Core would overwrite the
  operator package's binding. `TenantLimitsInterface` (default `UnlimitedTenantLimits`) is bound this
  way in `DomainServiceProvider`; do the same for any contract an operator package may replace.
  Enforced: `RecordQuotaTest` (a binding made before the provider runs wins).
- **Per-period usage is asked of the operator, only through `PeriodQuota`, and fails open.**
  `PeriodQuota::consume(key, unitKey, occurredAt)` requires a registered `PerPeriod` key, takes the
  tenant from `TenantContext` and calls Foundation's `UsageMeterInterface`; Core never computes the
  period. The operator is idempotent by unit key and period, so callers pass a natural key that a
  retry repeats (inbound: `contact:` + sha256 of tenant, platform and external id; `occurredAt`
  stable where the caller has a stable time, otherwise now). An operator error is reported and the
  unit allowed — deliberately the opposite of `RecordQuota`, because no person is there to retry.
  Without an operator package `UnlimitedUsageMeter` (bound with `bindIf`) allows everything.
  Enforced: `PeriodQuotaTest`.
- **A limit that refuses work, or a record that fills a limit, is announced through `LimitAnnouncer`,
  and only from `RecordQuota`, `PeriodQuota`, `MediaStorageGate` and `RecordLimitWatch` (review-enforced).** It dispatches the Core event
  `LimitReached`; Staff reacts (`NotifyAdminsOfLimit`), Tenancy takes no outward dependency. The
  announcer swallows and reports a failing listener, so telling people never changes the decision.
  `canCreate()` announces nothing. A record limit also announces after the record that took the last
  place is saved (`RecordLimitWatch::afterSaved()` from the five creation sites, on `afterCommit`, so a
  rolled-back record announces nothing). A new gate calls `LimitAnnouncer`, not the event directly.
  A per-period unit the operator's meter flagged `approaching` (`UsageDecision::approaching()`) is
  announced the same way, only from `PeriodQuota`, as `LimitApproaching` (`LimitAnnouncer::approaching()`);
  the unit is allowed all the same, a fail-open answer carries no flag, and Core sets no threshold of its
  own and none for records or bytes.
  Only Core's five creation sites call the watch (a Solution's record key gets refusal notices only), and
  two concurrent creates that both count N-2 miss the "filled" notice: accepted imprecision.
  Enforced: `RecordQuotaTest`, `PeriodQuotaTest`, `LimitNotificationTest`; the "only from" part is review only.
- **Outbound volume is consumed before the side effect, never around it.** `outbound_messages`
  through `OutboundVolumeGate` in `MessageSender::send` (after the idempotency reservation, which
  a refusal releases) and before upload-as-send in `FlowMessageSender` and
  `ConversationReplyService::sendMedia`; `call_executions` in `CallNodeHandler` before the
  transport and in `CallTester`. Unit keys come from idempotency keys (`UsageUnitKey::make`), so
  duplicates and retries spend nothing (a call's key is the engine's execution key plus the node id,
  so each loop pass is a new unit and a retried step is the same one); edits and typing are free. A refusal is
  `VolumeLimitReachedException`: "not sent, do not retry" — flow nodes take their `error` exit
  (`limit_reached`), nodes without one fail the session (a child resumes its parent with failed),
  jobs never retry it. A caller with a stable time passes it as metadata `volume_occurred_at`.
  Enforced: `OutboundGateCoverageTest` (every deliver/upload/send/execute call is gated or behind
  the funnel), `FlowEngineVolumeLimitTest`, `MessageSenderTest`.
- **Limits are answered by the operator package and counted by Core.** Records live in the tenant's
  schema, which the package cannot see, so `RecordQuota` (Core's `RecordQuotaInterface`, for the tenant in `TenantContext`) takes the current count from the caller, and
  the service that owns creation is the only place a counted record is created: `AssistantService::create()`
  (`assistants`), `CreateFlowAction` (`flows`, one `FlowDraft` per flow, counted tenant-wide), `ChannelService::create()`
  (`channels`, inactive included), `CreatePendingUserService` and `UserService::activate()` (`staff`: users with
  `is_active`, i.e. every account not deactivated, pending and suspended included, through `User::scopeCountedForLimit()`, the one seam for accounts that must not count, such as
  the platform's support user). `AclBootstrapService::createFirstAdmin()` creates a tenant's first admin without the
  check, deliberately. `FlowDraft::countForLimit()` and `Channel::countForLimit()` count the whole tenant, not the
  current assistant. A key unknown to
  `LimitRegistry` throws `LogicException` rather than meaning "no limit". Existing records stay when a
  limit drops below the count; only creating more is refused. Concurrent creates may exceed a limit
  by the number of parallel requests (accepted: tenant schema and landlord are different
  connections). Enforced: `AssistantLimitTest`, `FlowLimitTest`, `ChannelLimitTest`, `StaffLimitTest`, `RecordQuotaTest`, PHPat
  `CountableModelCreationTest` (`new` of a counted model outside its creators) and
  `Tests\Unit\Architecture\CountableModelCreationTest` (static creates; the countable models are
  listed once in `Tests\Support\CountableModels`).

- **Stored bytes are asked of the operator only through `ByteQuota`, in the media upload funnel, and one
  counter serves the gate and the report.** `ByteQuota::limit('media_storage')` requires a registered
  `Bytes` key; `MediaStorageGate` (called by `MediaUploader` after hashing, before any byte reaches the
  tenant's disk) refuses when `used + incoming > limit` and counts `StoredMediaBytes` (`SUM(media_blobs.size)`)
  only when a limit is set. Content the tenant already stores (same sha256) is never gated. Staff paths
  (`upload`, `api`) fail closed when the operator errors; inbound paths (`input_node`, `conversation`) fail open
  with the error reported, because nobody is there to retry. Concurrent uploads of new content may overshoot by
  the files in flight (accepted, as for records). The usage report is Foundation's `TenantUsageInterface`,
  implemented by `CoreTenantUsage`: a per-key counter registered in `TenantUsageCounters` by the owning domain
  (the four Records keys through their `countForLimit()` and `media_storage`; the same definition serves the
  refusal and the report) and run inside `TenantSwitcher::runForTenant()`; unknown and Pending tenants and
  uncounted keys answer `null`. Enforced: `MediaStorageGateTest`, `ByteQuotaTest`, `CoreTenantUsageTest`.
  Foundation's `BuilderModeUsageInterface` follows the same shape in `CoreBuilderModeUsage`: plain `bind`, the count
  (Staff's `User::countByBuilderMode()`, the `staff` limit scope) handed in as a closure by `DomainServiceProvider` so
  Tenancy imports no Staff class, run inside `runForTenant()`, null for unknown and Pending tenants (both reports
  decide which tenant is reportable through one `Infrastructure/ReportableTenants`)
  (`adr-20261123-builder-mode-usage-for-operators`). Enforced: `CoreBuilderModeUsageTest`.

- **The usage page asks the operator once per view, through `TenantUsageOverview`, and never breaks on it.**
  `PeriodUsageInterface::reportFor()` (default `NoPeriodUsage`, `bindIf`) is called only by `TenantUsageOverview`,
  at most once per page view (the admin usage page and the dashboard card, which is a lazy Inertia prop so the
  polling refresh does not ask again), never per key and never on a gate or in a job. An exception from the
  report, from `limitFor()` or from a counter is reported and turns the row into `unavailable`: an unreadable
  limit is never shown as "no limit", and `limited` stays true so the page does not claim that no limits are set.
  The state of each row (`unlimited`, `not_reported`, `unavailable`, `ok`, `near` from `NEAR_PERCENT` = 80,
  `reached` including a limit of 0 and use over the limit) is decided in `TenantUsageOverview`, which returns
  English labels and raw numbers; `UsagePresenter` (Http layer) translates and formats, because Tenancy takes no
  outward dependency. The numbers are display only and never enforce. Core does not cache them. Enforced:
  `TenantUsageOverviewTest`, `AdminUsageConsoleTest`.

- **Support access is off unless the flag is on, and a token is single use.** `issue()` throws
  when `tenancy.support_access.enabled` is false or the resolution mode is not `host`, and `POST /support/enter` answers 404 before it
  consumes anything. A token is stored hashed in the landlord `support_access_tokens`, lives 60
  seconds, travels in a POST body (never a URL) and is consumed by one conditional UPDATE that must
  change exactly one row; only `SupportAccessTokenStore` touches the table, and the other domains
  use `SupportAccessRedeemerInterface`. The `SupportAccessInterface` binding is a plain `bind`
  (Core is the only implementation), unlike the `bindIf` defaults above. Enforced:
  `SupportAccessIssueTest`, `SupportAccessTokenStoreTest`, `SupportAccessEntryTest`
  (`adr-20261007-support-access-through-platform-support-user`).

- **A stopped tenant is a mode, never a status, and Core asks the operator on every request and runtime job.**
  `TenantRequestRunner` asks `TenantAccessModeInterface` once per request into the `scoped` `CurrentAccessState`;
  the default is `AlwaysActiveAccessMode`, bound with `bindIf`. While stopped: unsafe methods on the builder,
  media, mini-app, hosted form submission (`f/submit`) and console routes answer 423 (`RefuseWritesWhenTenantStopped`; the platform support user passes; a
  route with no side effects opts out with `withoutMiddleware`; the only destructive exceptions are requesting and
  cancelling the workspace's deletion, so a stopped tenant's admins can leave, and requesting a workspace data export and
  deleting its archive, so they can take their data first), runtime jobs are dropped or postponed by
  `RespectsTenantAccessMode`, and `flow:sweep-subflow-timeouts`, `flow:sweep-form-timeouts` and `flow:sweep-overdue-automation-runs` skip the tenant. The tenant stays `Active` so
  console commands see it. A postponed job is re-queued as a delayed copy, never `release()`d (a release spends
  an attempt). Fail open: an operator that throws is reported and counts as active (`TenantAccessStates`). A
  gateway "Class@method" handler must run the job's middleware itself. The builder opens view-only rather than closed
  (decided with the owner on 2026-11-17): its page gets `flow.readOnly` from
  `RefuseWritesWhenTenantStopped::refusesWritesFor()`, the one rule, never re-derived in JS from `accessState`; the
  client hides editing and skips autosave, and a 423 `tenant_stopped` met mid-session switches it to view-only — the
  423 stays the protection. Every queued job in `app/` is either listed as runtime (and gated) or as keeping running. Enforced:
  `StoppedTenantRequestTest`, `StoppedTenantRuntimeTest`, `RespectsTenantAccessModeTest`,
  `RuntimeJobAccessModeTest` (`adr-20261008-access-mode-is-a-mode-not-a-status`).

- **A workspace data export reaches only the tenant's administrators and never carries a secret.** Requested,
  downloaded and deleted only by someone `TenantAdminDirectoryInterface` names (never the platform support user, an
  API token or an operator), checked in the requests rather than by a Gate ability; the archive is streamed behind
  the admin's session, never a signed link, and the Foundation `TenantDataExportInterface::pageUrl()` (Core's
  `CoreTenantDataExport`, plain `bind`) gives only the page on the tenant's own host. What goes in is
  `ExportCatalog`'s allow-list by column: a new tenant table, or a new column of an exported table, fails the
  coverage test until it is classified. The archive lives on the installation's disk under
  `tenants/{id}/exports/`, so the purge removes it with the tenant; the build uploads, then re-reads the tenant's
  landlord row and deletes its archive if the tenant is no longer served. Enforced: `ExportCatalogCoverageTest`,
  `ExportSecretsTest`, `DataExportConsoleTest`, `BuildWorkspaceExportJobTest`, `CoreTenantDecommissionerTest`,
  `CoreTenantDataExportTest`, `DataExportBoundariesTest` (`adr-20261210-workspace-data-export`).

- **Core's platform-wide settings are read and written only through `PlatformSettings`.** It is the only
  reader and writer of the landlord tables `platform_settings` (a ULID id, a unique key and its json value; no row means the default)
  and `platform_setting_events` (every change with its actor, also a reset). Fields are registered in the
  worker-lifetime `PlatformSettingRegistry` (immutable fields naming a config key for the default, frozen
  after boot outside testing); the service is bound `scoped` and reads the table once per request or job,
  with no cross-process cache, so a stored change applies from the next request or job and a running one
  keeps what it read. A stored value the field no longer accepts, and an unreadable table (reported once),
  answer the default (inside a caller's landlord transaction the read runs in a savepoint, so a failed read
  never aborts it on PostgreSQL; `TenantSlugChanger` reads before its transaction anyway); no platform setting
  guards access yet, so none fails closed. Writes check every key
  first (`InvalidPlatformSettingsException`, nothing written), then lock each row. Other domains read
  through `PlatformSettingsReaderInterface`; an operator package uses Foundation's `PlatformSettingsInterface`
  (`CorePlatformSettings`, plain `bind`). Who edits: in `single` mode the tenant's `admin` role (never the
  platform support user) on `admin/platform-settings`; in `host` mode that screen answers 404 (a tenant admin
  would change every tenant) and the `platform:settings` commands or an operator panel are the way. That check
  is `PlatformSettingsRequest::allows()` (the FormRequest both actions type-hint) in the controller and the FormRequest, not a Gate ability or a policy,
  because `Gate::before` passes an admin on every ability. The screen's field labels are the lang keys
  `console.platform_settings.fields.<key with dots as underscores>`, falling back to the field's English
  label; the Foundation definition carries no translation key. Packages
  and Solutions do not register fields here. Enforced: `PlatformSettingsTest`,
  `AdminPlatformSettingsConsoleTest`, `PlatformSettingsCommandTest`; the "only through" part is review only.

## Rules

- **Open the `landlord` connection only inside `app/Domains/Tenancy`.** Other domains depend on
  a `Tenancy/Contracts` interface. Why: tenant isolation stays auditable in one place.
  Review only — no PHPat rule covers it. Known exceptions: the install and
  migrate console commands (`InstallPlatformCommand`, `InstallCommand`, `MigrateSmartCommand`) and
  `App\Console\Platform\ArtisanPlatformMigrator` (run by `platform:update`) open
  the connection to run platform migrations (`migrate --database=landlord --force`, no `--path`,
  so every registered migration path runs; `database/settings` is not one of them — the settings
  migrations are tenant-scoped, so `config/settings.php` leaves `migrations_paths` empty and they
  run only through `MigrationScope::settings()`), and `AppServiceProvider` loads
  `database/migrations/landlord`. Only installation operator packages (SaaS, monitoring) may open `landlord`, and only for
  their own tables (`saas_*`; the `pulse_*` and `telescope_*` tables for monitoring); they never write `tenants` or `webhook_registry`,
  and tenant data deletion never touches their tables. Plugin and Solution packages have no landlord access
  (`adr-20261005-extension-packages-own-landlord-tables`, amended 2026-10-08;
  `adr-20261023-operator-packages-own-landlord-tables`).
- **A tenant API token never chooses its tenant.** A request with a bearer token is resolved by host
  (or by `single` mode's configuration) like the console, and the token is looked up only inside that
  tenant's schema; there is no landlord token table and no tenant taken from a token
  (`adr-20261119-tenant-api-tokens`, proposed). Review only.
- **In workers, change tenant only through `TenantSwitcher::runForTenant()`**; never set
  `search_path` or the context directly. Review only.
- **Core is not the control plane.** No SaaS logic, billing or onboarding belongs in Core, and
  self-hosted and SaaS must not produce two different core architectures. Source: the vision note
  `docs/platform/architecture/vision.md` (deleted in 2026-10, reachable only through git history), and `docs/idea-brief.md` §5 (the multi-tenant shell is
  the owner's separate closed product). Review only. *(proposed)*
- **Do not add outward dependencies to Tenancy.** `TenantProvisioningService` is the only class
  allowed to reach into other domains (Staff, Channels), and it is the source of both import
  cycles; new needs go through a contract the other domain implements. *(proposed)*
- **Write `webhook:<hash>` keys only through `WebhookRegistryWriter`.** The class states it is
  the only writer; `Webhook/Services/WebhookRegistryResolver` also writes the key today, and the
  `webhook:` prefix is spelled in three places. *(proposed)*
- **Removing a tenant is irreversible, announced and cancellable when the tenant asks for it.** Only through
  `TenantDecommissionerInterface` (Core's `CoreTenantDecommissioner`). The first step makes the tenant unserved
  (Inactive), so a failed run never leaves it half removed and served; every step can be repeated; a Pending
  tenant is refused. `TenantDecommissioned` is dispatched after the schema drop and before the row delete, so
  delivery is at least once and listeners are idempotent. Nothing is backed up. Self-deletion: host mode only,
  only where the operator's `TenantSelfDeletionPolicyInterface` allows (Core's default: never); there is no owner
  role, so any tenant Admin except the platform support user may request it; every admin is mailed; it starts
  24 h later and any admin may cancel until it starts; a request and its notice commit together. One unique job
  per tenant on `tenancy.decommission` (connection `redis-long`). Enforced: `CoreTenantDecommissionerTest`,
  `DecommissionTenantJobTest`, `TenantsStartDeletionsCommandTest`, `AdminWorkspaceDeletionConsoleTest`,
  `TenancyRemovalPortsTest`.
