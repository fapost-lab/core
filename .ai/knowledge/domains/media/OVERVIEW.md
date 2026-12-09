---
id: domain-media
type: domain
status: active
summary: Deduplicated tenant file storage, folders, per-channel upload cache, ingestion, flow references
domains:
  - media
topics: []
load: domain
paths:
  - "app/Domains/Media/**"
  - "app/Jobs/Media/**"
  - "app/Http/Controllers/Media/**"
  - "app/Http/Requests/Media/**"
  - "app/Http/Resources/Media/**"
  - routes/media.php
  - config/media.php
  - "database/migrations/tenant/*media*"
  - "tests/*/Domains/Media/**"
  - "app/Http/Controllers/Admin/Media*Controller.php"
  - "app/Http/Requests/Admin/*Media*"
  - "resources/js/pages/Console/Media/**"
  - routes/media-public.php
reviewed_at: 2026-12-10
---
# Media

## Responsibility

Media stores tenant files once per unique content, in the tenant's own storage. Staff organise
files in folders, which are database rows rather than filesystem paths. Media keeps a
per-channel cache of provider file ids, so a file is uploaded to a messenger once and then
reused. It also ingests files received from providers and files contacts upload through a form's file field
(`MediaIngestorInterface::ingestUpload()`, source `form`), renders previews, and tracks which flow
definitions reference which file, so a file in use is not deleted silently.

## Boundaries

- **The channel asset cache belongs to Media.** Its table (`media_channel_refs`, unique per blob
  and channel), model, repository and dispatcher all live here. Channels only contributes
  uploader and downloader adapters, through the container tags `media.channel.uploader` and
  `media.channel.downloader`.
- **A channel receives media in one of two ways, decided by Media's dispatcher.** A channel with an uploader
  (Telegram) gets a provider file id, cached per blob and channel together with the kind the provider stored it as (resent by that kind, see the rules). A channel that can only fetch media by URL
  (Viber) declares a link policy and gets a signed public link minted per send, never cached and never stored;
  it reaches the payload as `media.url` with `mime_type`, `size`, `file_name` and `kind`. The channel never mints
  links.
- Depends on Flow's concrete `FlowDefinition` for reference tracking, through a
  `FlowDefinition::saved` hook (and a `deleted` one that drops a pruned version's references) registered in
  `Providers/MediaServiceProvider.php`. *(inferred:
  this dependency points the wrong way; Flow could report references to Media through a port)*
- Depends on the `Channel` model; Telegram's media adapters throw Media's exceptions, so Media
  and Channels import each other.
- Consumers: Flow (dispatcher, ingestor, media service — `InputNodeHandler`, `FlowMessageSender`,
  `ValidateFlowService`, `FormUploadService`), Forms (its file answers' cleanup, `FormFileEraser`), Conversation
  (operator replies, media fetch), the console's media library.
- **Sources decide who sees and who deletes a file.** `upload` and `api` are staff files; `input_node`,
  `conversation` and `form` come from contacts: they fail open on the storage quota (`MediaStorageGate`), the owner
  erasure deletes them, and `conversation` and `form` are hidden from the library (`MediaFile::inLibrary()`). A `form`
  file is reached only through its submission (the thread's form card, `ViewContacts`) and lives as long as its
  `form_uploads` row (`adr-20261210-forms-file-answers`).

## Entry points

- Bindings: `Providers/MediaServiceProvider.php`. Uploader, dispatcher, ingestor and
  `MediaService` are `scoped`. The three channel registries (uploader, downloader, link policy) are `scoped` too:
  they build their services from the `media.channel.*` tags, and a connector's media service may depend on
  tenant-scoped bindings, so a registry must never outlive a request or job
  (`adr-20261016-connector-package-type`). Repositories are singletons.
- HTTP: `routes/media.php` (`auth`, `tenant`, `verified`; the signed raw-file route drops
  `auth`), controllers in `app/Http/Controllers/Media`.
- Public media links: `routes/media-public.php` (`tenant` and a per-link throttle only, no `web`),
  `app/Http/Controllers/Media/PublicMediaController.php` over `PublicMediaLinkResolver`; links are minted by
  `PublicMediaLinkIssuer` on the tenant's own host (`TenantHost::urlFor`), with lifetimes from
  `media.public_links`.
- `app/Jobs/Media/CleanupSoftDeletedMediaJob.php` (queue `messaging.system`, daily).
- Admin UI: `app/Http/Controllers/Admin/MediaController.php` and `MediaFolderController.php` on the
  `admin` stack (pages `resources/js/pages/Console/Media`), over `MediaLibraryService` and
  `MediaFolderService`.
