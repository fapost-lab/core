---
id: adr-20261210-forms-file-answers
type: adr
status: accepted
date: 2026-12-10
domains:
  - forms
  - media
  - flow
paths:
  - app/Domains/Forms/Models/FormUpload.php
  - app/Domains/Forms/Repositories/FormUploadRepository.php
  - app/Domains/Forms/Services/FormFileEraser.php
  - "app/Domains/Forms/Jobs/**"
  - app/Domains/Forms/Validation/FormUploadLimits.php
  - app/Domains/Forms/Enums/FormFileTypeGroup.php
  - app/Domains/Flow/Services/FormUploadService.php
  - app/Domains/Flow/Services/FormUploadClaimer.php
  - app/Http/Controllers/Forms/HostedFormUploadController.php
  - app/Http/Requests/UploadFormFileRequest.php
  - config/forms.php
  - "database/migrations/tenant/*form_uploads*"
  - app/Domains/Flow/Services/FormSubmissionService.php
  - app/Domains/Flow/Services/FormSubmissionTranscript.php
  - app/Http/Controllers/Console/ConversationController.php
  - app/Domains/Flow/Handlers/FormV2NodeHandler.php
  - resources/js/shared/forms/upload.ts
  - resources/js/shared/forms/fields/FileField.vue
  - resources/js/forms/hostedUpload.ts
  - resources/js/tma/api/tmaUpload.ts
  - app/Http/Controllers/Tma/TmaFormController.php
  - app/Infrastructure/Erasure/OrphanCollector.php
reviewed_at: 2026-12-10
summary: Why a form's file is uploaded before the submission and claimed by it, stored as a form media file anchored only by its form_uploads row, limited by author-chosen type groups within config ceilings and a per-link byte budget, downloaded as an attachment, never mapped to the contact, and not malware-scanned yet (amends adr-20261130-forms-own-schema-editor)
---
# A form's file answer is uploaded before the submission and claimed by it; the file is a `form` media file whose only anchor is its `form_uploads` row

Approved by the owner at the design gate of task `forms-file-field` (spec `forms-data-collection`, phase 4; all five
gate recommendations taken, "Одобряю", 2026-12-09). **Amends `adr-20261130-forms-own-schema-editor`**, whose MVP left
file fields out ("file/contact/location fields … are out until needed"): `file` is now a form field type.

## Context

A form author wants a contact to attach files (a CV, a photo report) on the Mini App or the hosted page. The upload
path is open to whoever holds the link — on the hosted page the token is the only credential — and the bytes are
served back to operators from the panel's own origin. The request body is capped at 32 MB by the web server and PHP
(`client_max_body_size`, `post_max_size`). The platform scans nothing for malware today, inbound Telegram files
included. A contact's files must go with the contact's erasure (`adr-20261130-erasure-from-a-snapshot`), and the
submission path records an accepted submission once, under the session lock, in one transaction
(`adr-20261202-forms-submission-path`).

## Decision

- **A separate upload before the submission, answering with a handle.** `POST f/upload` (hosted page: `tenant`, no
  `web` group, JSON only, `RefuseWritesWhenTenantStopped`) and `POST tma/api/forms/{form}/upload` (Mini App,
  `tma.auth`) take one multipart file for one field (`UploadFormFileRequest`: token, field, file under the 32 MB hard
  ceiling), throttled by the named limiter `forms-upload` (20 a minute per link, keyed by the token's hash, 60 per
  address). Flow's `FormUploadService` resolves the link exactly as the submission does (`FormLinkResolver`: inspect,
  session, binding, verify; for a Telegram link the initData person must be the session's contact), requires the link
  unused, the session still waiting at the link's node and the field a `file` field of the link's version, checks the
  limits, ingests the file and writes one `form_uploads` row whose id is the handle. Nothing is written before the
  token is verified, the token is not consumed and the session is not locked: an upload changes nothing of the
  session.
- **The submission claims its handles.** A file answer is a list of handles; `FormField` checks only the shape (ids in
  uuid form, distinct case-insensitively, `required` means at least one, at most the field's file count). `FormUploadClaimer` checks each
  handle is an unclaimed upload of this link (`token_id` = the submission id), for this field and form: before the
  transaction (`problems()`: a wrong handle is a 422 on its field and burns no link) and again inside the transaction
  that marks the link used, reading the rows `FOR UPDATE` (`claim()`; a handle claimed or deleted meanwhile throws,
  the rollback takes the mark back, and the answer is the same 422). Claimed rows get `claimed_at`, and the handles
  are replaced by descriptors `{media_file_id, name, kind, mime_type, size}` — the input node's shape — before
  anything is stored: the session state (`submission.answers` and `save_to`), `form_submissions` and the transcript
  entry hold files, never handles.
- **A new media source `form`, ingested through `MediaIngestor::ingestUpload()`.** The ingestor wraps the uploader's
  `uploadFromUploadedFile()`: the stored object's extension comes from the content (`guessExtension()`), the client's
  name is only the file's label (last path segment, no control characters, at most 255 characters). `form` files fail
  open on the storage quota like the other inbound sources, are erased like `conversation` and `input_node` files, and
  are hidden from the staff media library.
- **The author picks type groups within the platform's ceilings.** A `file` field has three constraints: `max_files`,
  `max_size_mb` (count kind) and `accept`, a new constraint kind (`FormConstraintKind::TypeGroups`) listing
  `FormFileTypeGroup` cases — `images`, `documents`, `audio`, `video`; none named means images and documents. The
  author only narrows: the platform's values in `config/forms.php` (`uploads`: 10 MB a file, 5 files a field, 50 MB a
  link, the MIME types of each group) are capped again by `FormUploadLimits`' hard ceilings (32 MB a file, 10 files a
  field), and a group's types count only when `media.allowed_mime_types` also allows them. No archives, JSON, SVG or
  HTML: the content comes from an anonymous link holder and cannot be checked. The type is judged from the content
  (finfo), never from the name or the client's Content-Type.
- **The ceilings are configuration, not a stored setting.** They are bound to the request body limit of the web server
  — infrastructure, set before the application runs — as `config/media.php`'s size and type allowlist are, which is
  what `adr-20261016-runtime-settings-in-database` leaves in configuration. `config/forms.php` reads no `env()`;
  the per-form choice is the author's, in the schema.
- **A byte budget per link**, the sum of `form_uploads.size` of its token, replaced files included: checked before the
  file is stored and read again after its row is inserted, so uploads of one link that ran side by side cannot keep
  more than the budget (when over, that upload's row and file go and the contact gets the "too large" message). A race
  may refuse both of two uploads that would not both fit; it never lets a link keep more.
- **The `form_uploads` row is a form file's only anchor.** The file lives while its row lives: unclaimed rows are
  pruned an hour after their token expired (`expires_at`, as the token's use marks are kept), by `PruneFormUploadsJob`
  hourly over the active tenants — the row first and only while unclaimed, then the file, so a claim that lands in
  between keeps its file. Deleting a form collects its rows' media ids in the deleting transaction and
  `DeleteFormFilesJob` removes the files after the commit. Rows go with their contact and their form by foreign key;
  the contact's and the assistant's erasure read them into the snapshot first (amendment of
  `adr-20261130-erasure-from-a-snapshot`, 2026-12-10). `media_file_id` has no foreign key: a restrict would block
  Media's own deletes, a cascade would hide a file's loss. `FormFileEraser` is the one place Forms force-deletes its
  files (only `form` files of the tenant, trash included).
- **Malware scanning is out of scope.** Its hook point is named in `FormUploadService`: after every limit passed and
  before `ingestUpload()`, nothing stored yet; a scanner is a task of its own.
- **Operators download, they do not render.** The form entry of the transcript carries the files twice: as the field's
  value (`{media_file_id, name, size}`, never a link) and as the entry's `media` descriptors, so the message eraser
  and the thread see them. The operator's thread draws them inside the form card, not in the attachments block; a
  short-lived signed `media.files.raw` link is built per render, only for an operator holding `ViewContacts` (the
  answers export's right), and is never stored. `FilesController::raw` serves a `form` file as `attachment` with
  `nosniff`; only a raster image of a fixed allowlist (jpeg, png, gif, webp) goes inline, for the card's preview. The
  answers CSV writes the files' names, never links.
- **A file field never maps to a contact attribute.** Validation refuses a `contact_mapping` that names one
  (`contact_mapping_file_field`, raised by `FormReferenceChecker`, which reads only the flow assistant's own forms, so
  another assistant's form tells nothing about its fields); `form@2` skips a file answer at runtime for a flow
  published before, and the builder's mapping list leaves file fields out. Why: a file named in a surviving contact's
  attributes is kept by the erasure (`namedByContacts`), and a profile field cannot hold a file anyway.

## Alternatives

- **Multipart files inside the submit.** Every file of a form under one 32 MB body, a 422 on any field forces the
  contact to upload every file again, no progress per file, and the session lock held while bytes are written.
  Rejected for the separate upload.
- **Reusing the `input_node` source.** Erasure would have worked unchanged, but contacts' uploads would appear in the
  staff media library and the orphan sweep could not anti-join on one source. Rejected for `form`.
- **One fixed platform type list, the author setting only count and size.** A CV form wants documents only, a photo
  report images only; the groups cost one constraint kind and one editor control. Rejected.
- **Scanning with ClamAV in this task.** A new infrastructure dependency (a daemon in the image, self-hosting docs)
  while no inbound path is scanned; the content allowlist, no archives and attachment-only downloads cover the main
  risk. Deferred, with the hook point named.
- **Serving form files inline, as the media library does.** The bytes come from an anonymous link holder and would
  render on the panel's origin. Rejected for `attachment` + `nosniff`.

## Consequences

- Irreversible once used: the type name `file` in form snapshots and `form` in `media_files.source` are never renamed
  or removed (snapshots are immutable; files keep their source); a rollback is code only and must keep both readable.
- The staff media library now hides both `form` and `conversation` files through one scope, `MediaFile::inLibrary()`,
  applied at every library entry point — the list, show, picker, references, admin search and the REST CRUD. Before,
  only an uncalled `MediaService::listFolderContents` filtered, so transcript attachments and form files reached the
  library; review finding F1 of this task found it and the autopilot run decided the fix. The signed raw download is
  the one path that does not filter: it must reach form files for the thread's card.
- Fail-open quota for `form` lets a link holder write while the operator's quota check is broken; the per-link budget
  and the limiter bound it.
- `<input type=file>` in Telegram's WebView is limited on some clients (older desktop clients); a contact there has no
  automatic fallback to the hosted page.
- Form files have no retention of their own: they live as long as their submission, contact and form.
