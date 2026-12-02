---
id: adr-20261202-forms-submission-path
type: adr
status: accepted
date: 2026-12-02
domains:
  - forms
  - flow
paths:
  - app/Domains/Flow/Services/FormSubmissionService.php
  - app/Domains/Flow/Orchestration/FormSubmissionResumer.php
  - app/Jobs/Flow/ContinueAfterFormSubmissionJob.php
  - routes/forms-public.php
  - "app/Http/Controllers/Forms/**"
  - app/Http/Controllers/Tma/TmaFormController.php
summary: Why a form submission is found by inspecting its token, recorded under the session lock with the token id as submission id, accepted once per link for both audiences, checked against the initData identity in the Mini App, and continued by a queued runSession() job
---
# A form submission is recorded under the session lock and continued by a queued job; its id is the link token's id, and every link is accepted once

Approved by the owner at the design gate of task `forms-submission-resume` (spec `forms-data-collection`, phase 2; all
five gate recommendations taken, "Одобряю", 2026-12-02).

## Context

The `form` node parks its session `waiting_input` and leaves by `submitted` once its marker holds a `submission`
(`adr-20261202-forms-node-wait-and-delivery`). The answers arrive over HTTP from the Telegram Mini App or the hosted
page, carrying nothing but the link token. The spec rules out feeding them through `MessageRouter` (it classifies by
text and commands), asks for the inbound messages' `(tenant, contact, assistant)` lock, and for a repeat of a
submission never to move the session twice. A Telegram link is backed by initData but was never marked used; a
hosted link is single-use.

## Decision

- **Finding the session.** `FormLinkTokenService::inspect()` checks signature, expiry and audience and writes nothing;
  its claims only name the session to load. The expected binding is then built from that session (current tenant,
  session, current node, the marker's form version) and the token verified against it — never its own proof.
- **Recording under the lock, running in a job.** `FormSubmissionService` re-reads the session under
  `LockScope::ofSession()`, checks that it still waits at the node for this link, validates the answers against the
  version's schema in the session's language (session's assistant current), and only then, in one transaction, marks
  the token used and writes `system.form.{node}.submission` = {id, answers} with the session's optimistic lock. After
  commit it queues `ContinueAfterFormSubmissionJob` (`flow.execution`, releases on a busy lock, one hour), whose
  `FormSubmissionResumer` runs `FlowEngineInterface::runSession()` under the same lock only while the marker still
  holds that submission — the `FlowQuestionResumer` precedent; `FlowEngineInterface` is unchanged.
- **The submission id is the token id** (server-made, one per form send). The use mark in `form_link_token_uses` is
  written for both audiences on acceptance, so every link is accepted once; a Telegram link may still be opened any
  number of times. A repeat is answered `200 accepted`; a recorded submission not yet taken gets its continuation
  queued again.
- **Who may submit from the Mini App.** The channel whose bot signed the initData belongs to the session's assistant
  and is of the contact's platform, and the initData user id is the contact's `external_id`; otherwise `403`.
- **HTTP.** `POST tma/api/forms/{form}/submit` (`tenant`, `tma.auth`, no CSRF, throttled) and `POST f/submit`
  (`tenant`, no `web` group, JSON only, throttled; token in the body). `200`, `422` per field, `404` for a link that is
  not this session's, `410` expired, `409` the session no longer waits, `403`, `503` + `Retry-After` on a busy lock.

## Alternatives

- Running the session synchronously in the request: holds the request and the lock for the whole chain of nodes, and
  a failed run would fail an already accepted submission. Rejected for the queued continuation.
- A client-generated submission id and a new `form_submissions` table: forgeable, a migration for one mark that
  `form_link_token_uses` already keeps. Phase 4 (export of answers) may add its own storage.
- A new `FlowEngineInterface` method writing the submission and running the loop: duplicates `runSession()`.
- Leaving the Telegram identity check as a hook for the Mini App item: anyone with the bot and a leaked link could
  submit for another contact.

## Consequences

- A second writer of `system.*` state outside `FlowSessionPersister` (ARCHITECTURE, "One state model"); it writes only
  the submission key of a whitelisted writer.
- A submission written but not continued (job lost) is taken by the contact's next message or by a repeat of the
  submission; the timeout sweeper never times out a marker that holds a submission.
- Rolling back is code only: Telegram use marks left behind are pruned an hour after their tokens expire.
