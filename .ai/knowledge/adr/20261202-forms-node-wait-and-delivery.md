---
id: adr-20261202-forms-node-wait-and-delivery
type: adr
status: accepted
date: 2026-12-02
domains:
  - forms
  - flow
  - channels
paths:
  - app/Domains/Flow/Handlers/FormNodeHandler.php
  - app/Domains/Flow/Services/FlowFormUsage.php
  - app/Domains/Forms/Services/FormLinkUrls.php
  - app/Domains/Flow/Handlers/AbstractFormNodeHandler.php
  - app/Domains/Flow/Handlers/FormV2NodeHandler.php
summary: Why the form node waits waiting_input with its link snapshot in system.form state, opens a Mini App only through Foundation's web-app button on https tenants (hosted link otherwise, token masked in the transcript), and why a form a flow or live session uses cannot be deleted
reviewed_at: 2026-12-09
---
# The `form` node waits `waiting_input` with its link snapshot in state, opens a web app only through Foundation's channel-neutral button, and a form in use cannot be deleted

Approved by the owner at the design gate of task `forms-node-handler` (spec `forms-data-collection`, phase 2; all eight
gate recommendations taken).

## Context

The `form` node sends a contact one screen to fill in and waits for the answers, which arrive later through a separate
submission path. It needs a way to wait, a place to keep what the link is bound to, a way to put a Telegram Mini App
behind a button without Flow building Telegram markup, a link for channels without a Mini App, and a rule for deleting
a form that flows still send. Foundation 0.51 had no button that opens an address, and Forms may not depend on Flow.

## Decision

- **Waiting.** The node returns `waiting` (session `waiting_input`). A message from the contact runs it again: after
  the link's expiry it leaves by `timeout`, before it the node keeps waiting and sends nothing. A silent contact is moved
  on by a timeout sweeper (a later item). The submission path writes the accepted answers into the marker as
  `submission` and runs the node, which leaves by `submitted`.
- **Snapshot in state.** `system.form.{node}` holds `form_id`, `form_version`, `audience` and `expires_at` — never the
  token — so `form` joins the `system.*` writer whitelist; no column on `flow_sessions`.
- **Web-app button.** Foundation 0.52 adds `ButtonAction::OpenWebApp`/`OpenUrl` (an `https` URL, no payload) and
  `ChannelCapability::WebAppButtons`; Telegram declares the capability and `TelegramReplyMarkup` maps the action to
  `web_app`. The node offers the Mini App (and a `telegram` token) only where the delivery channel declares the
  capability and the tenant is served over `https`; every other contact gets the hosted link `f/{token}` with a
  single-use `hosted` token. Only the `form` node produces a web-app button: `send_message` and `input` drop a
  `web_app_url` on an author's button.
- **The hosted token stays out of the transcript.** `FlowMessageSender` passes the transcript a copy of the text with
  the token masked (`transcript_text`), at capture time, so it reaches neither the logging queue nor the row.
- **A form in use is never deleted.** Forms owns `FormUsageInterface`; Flow implements it (`FlowFormUsage`). In use: a
  draft (flow or template) of the assistant or an active published version with a `form` node naming the form, or a
  pending or in-flight session of the assistant on any version with such a node.
- **Picking and context.** Until the builder's own panel, the form is named by id in the schema form; the node needs a
  contact, so a contactless flow with it is refused at publish.

## Alternatives

- `delayed(resumeAt)` → `paused`, as `ask_person` does: the timeout comes free, but every message of the contact while
  the form is open (up to 30 days) is answered "busy". Rejected for the spec's `waiting_input` and a sweeper.
- A `form_version` column on `flow_sessions`: a migration for a value only this node reads. Rejected; state is easier
  to take back.
- Telegram markup built in Flow, or a plain link in every channel for v1: the first breaks the channels rule, the
  second loses the Mini App's initData check. Rejected for the Foundation contract.
- Masking with a tagged `MessageRedactorInterface`: the raw token would still sit in the `messaging.logging` queue
  payload and `failed_jobs`, and the chain is an install-level hook. Rejected.
- A usage index table maintained at publish (as for templates): more moving parts than a scan that runs only on delete.

## Consequences

- The hosted link answers 404 until the hosted page lands; a tenant without `https` never gets the Mini App.
- The usage scan reads published versions across the tenant (they carry no assistant) and takes no lock against a
  publish at the same moment; both only ever keep a form, and a form deleted in between makes the node leave by `error`.
- A sender may now hand the transcript a different text than it sent (`transcript_text`); only `FlowMessageSender`
  does, computed by Core.
