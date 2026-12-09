---
id: glossary-media
type: glossary
status: active
summary: Blob vs file, folder, channel ref, reference, extractor, dispatcher, ingestor, source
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
reviewed_at: 2026-12-10
---
# Media glossary

## Blob

The stored bytes, unique per tenant and SHA-256.

## File

The user-visible, soft-deletable entity that points at a blob. Several files may share a blob.

## Folder

A node in the database folder tree, with a `path_cache` breadcrumb.

## Channel ref

A cached provider file id for one blob on one channel, with an optional `expires_at`.

## Reference

A record that a flow definition's node points at a file.

## Extractor

The component that walks flow node JSON for `config.media_file_id`.

## Dispatcher

`MediaDispatcherInterface`: prepares a file for sending to a channel, uploading on first use.
Its `alreadyDelivered` result means the upload itself was the send (Telegram).

## Ingestor

`MediaIngestorInterface`: downloads a file from a provider, stores it through the upload
pipeline, and seeds the channel ref (`ingestFromChannel()`); or stores a file uploaded over HTTP by a contact
(`ingestUpload()`), naming the stored object from the content and keeping the client's name only as a label.

## Source

Where a file came from: `upload`, `input_node`, `api`, `conversation`, `form` (a file a contact attached to a form's
file field). `conversation` and `form` files are not library files (`MediaFile::inLibrary()`).

## Inbox folder

The root folder that input nodes save received files into.
