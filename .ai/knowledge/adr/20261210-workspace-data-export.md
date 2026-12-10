---
id: adr-20261210-workspace-data-export
type: adr
status: accepted
date: 2026-12-10
domains:
  - tenancy
paths:
  - "app/Infrastructure/DataExport/**"
  - app/Domains/Tenancy/Services/CoreTenantDataExport.php
  - app/Http/Controllers/Admin/DataExportController.php
  - config/data_export.php
  - "tests/Feature/DataExport/**"
  - app/Http/Requests/Admin/DataExportRequest.php
summary: "Workspace data export: admin-only, one long redis-long job, column allow-list guarded by coverage and secret-marker tests, ZIP on the installation disk for 7 days, upload-then-recheck closes the race with deletion, works while stopped"
reviewed_at: 2026-12-10
---
# A tenant's administrators export the workspace's data as one ZIP, built by one long job from a column allow-list and kept on the installation's disk for 7 days

## Context

A workspace scheduled for deletion must be able to take its data first (GDPR Art. 28(3)(g) return-or-delete, Art. 20
portability), in any access mode including `stopped`, and on any installation, not only the SaaS one. The owner
approved the product shape in `packages/fapost-saas#tenant-data-export` (2026-12-09) and Core's design at the gate of
task `tenant-data-export` (2026-12-10). A secret that reaches an archive cannot be taken back. A deletion keeps its
promised date and does not wait for an export. Conversation messages and flow logs live in monthly partitions behind
their domains' stores.

## Decision

- **Seam.** `app/Infrastructure/DataExport` composes the export, like Erasure: it reads plain tables through one
  declarative allow-list (`ExportCatalog`) and the two partitioned tables only through domain ports
  (`ConversationExportReaderInterface`, `FlowLogExportReaderInterface`). Domains never depend on the seam
  (`DataExportBoundariesTest`).
- **Allow-list by column.** Each exported table names its columns; a new column is not exported until someone
  classifies it. `ExportCatalogCoverageTest` fails for any tenant table that is neither exported nor excluded with a
  reason, and for any unclassified column of an exported table. `ExportSecretsTest` seeds markers into every secret
  column and table (channel tokens and config, webhook endpoint token and secret, question tokens, password and
  remember token, API token hashes, credentials, OAuth grants, sessions, reset and activation tokens, support access
  entries) and finds none in the archive's bytes. The platform support user's row is left out of `users`; soft-deleted
  media and `limit_refusals` are excluded; Solution tables are not exported (they need a Solution → Core contract)
  and the manifest says so.
- **Record.** `workspace_exports` in the tenant schema; one active export per tenant (partial unique index on
  `tenant_id` for `queued`, `building`, `ready`). It goes with the schema.
- **One long job.** `BuildWorkspaceExportJob` on `redis-long`, queue `data.export`, its own one-process `exports`
  supervisor, timeout 1500 s below the connection's `retry_after`, `tries = 1`. Keyset batches inside, no long
  transaction (it would hold locks on the partitions and stall their upkeep), so the archive is not a point-in-time
  snapshot and the manifest says so. Media from the installation's disk is staged into the worker's directory when
  reached (`ZipArchive` reads sources only at `close()`) and stored uncompressed. Which disk a file is read from is
  decided per blob by `media_blobs.storage_disk` — a `tenant` blob (the client's own bucket) is only listed in the
  manifest, any other is read from the installation's disk — an exception to the media rule that reads go to the
  disk resolved now, approved with the product design (2026-12-09: installation media in the ZIP, client-bucket
  files only listed) and recorded in the media rules; a file gone meanwhile is a
  `missing` line in the manifest. A ceiling (`DATA_EXPORT_MAX_BYTES`, 5 GB) and a free-space check end an export
  `failed` with `size_limit`. No new dependency.
- **Storage.** `tenants/{id}/exports/{exportId}.zip`, always on `TenantMediaDisk::installation()`, never in a client
  bucket, so `TenantMediaPurger` removes it with the tenant; not counted in `media_storage`. Ready for 7 days;
  `exports:prune` (hourly) removes expired, stalled and orphaned archives and stale staging directories.
- **Race with deletion.** The job uploads first, then reads the tenant's landlord row again and deletes its own
  archive when the tenant is no longer served. Since `TenantDecommissioner` stops serving before it purges, either
  the purge comes after the upload and removes the archive, or the check after the upload sees the tenant unserved.
- **Access.** Only an administrator of the tenant as `TenantAdminDirectoryInterface` answers (never the platform
  support user, never an API token or an operator), checked in the requests, not by a Gate ability. Download is a
  streamed response behind the admin's session, never a signed link. Request and delete-file are open to a stopped
  tenant (amendment to `adr-20261008-access-mode-is-a-mode-not-a-status`); the build, prune and notice jobs keep
  running while stopped. Requested, downloaded and deleted are audited by the console's write path; an export
  becoming ready is not, because `AuditTrailInterface` records what people did, from write paths, never from a queued
  job (the design's `data_export.ready` entry was dropped for that reason).
- **Contract.** Core binds Foundation's `TenantDataExportInterface` (0.53.0) with a plain `bind`: `pageUrl()` is the
  page on the tenant's own host (`TenantHost::urlFor`), null for an unknown or unserved tenant, in `host` and
  `single` modes alike; no side effects, nothing about whether an export exists.

## Alternatives

- Erasure-style segments: the ZIP grows in one worker's temporary file, which another container does not have;
  segments with parts on the shared disk stay the growth path.
- `zipstream-php` streaming to the disk: half the disk, but a new dependency; not now.
- Records in the landlord: landlord access outside Tenancy, and the record would outlive the schema.
- A deny-list of columns: a new secret column would leak silently.
- A signed download link in mail: a forwarded mail would hand the data past the admin check.
- Deletion waiting for an export: breaks the promised date and the 24-hour notice.

## Consequences

- Every new tenant table or column of an exported table forces a decision through `ExportCatalogCoverageTest`.
- A workspace over the ceiling, or one that does not fit in 1500 s, cannot export in one piece; the admin sees why.
- Exports run one at a time per installation by default; raise the supervisor's processes for more.
- Free text an author typed (a literal header in a flow node, a variable) is exported as their data.
- A webhook secret a flow built before v0.25.0 still holds inside `flow_triggers.config` or the flow JSON is
  exported as-is: the allow-list works by column, not by key inside JSON. Such a trigger never worked, and saving a
  draft drops the key. The owner decided on 2026-12-10 to leave it, not to strip it in the export.
- The audit log is exported with the operator's name on support-session entries, which the console already shows
  to the tenant's administrators.
