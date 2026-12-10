# Roadmap — Forms / Data Collection

Destination: a contact fills a multi-field questionnaire on one form screen (Telegram
Mini App or hosted page), validated once against a single schema on both client and
server, and the flow session resumes on submission through a dedicated path — with
answers mapped into the contact record, the transcript and an export, and the form
itself authored on the kit (Inertia + Vue) without touching code.

## Phase 1 — Foundation

Goal: the domain and security primitives exist. Done when: a form can be created and
stored with a schema, and a submission payload can be validated against that schema by
server-side rules, with a signed token that round-trips through verification.

- [x] `tma-initdata-hmac` — Real Telegram initData HMAC verification in `TmaAuthMiddleware`, replacing the
  "401 outside local" stub
- [x] `forms-domain-model` — `Forms` domain: `forms` migration (ULID, `schema` JSON, `version`,
  `assistant_id`), model and repository
- [x] `forms-link-token` — Signed link token bound to `(tenant, session, node, form_version)` with a TTL;
  single-use for the hosted page
- [x] `forms-answer-validation` — Server-side validation of submitted answers against the form's schema (schema →
  Laravel rules), returning per-field errors
- [x] Schema editor decided: our own editor on the kit, no third-party builder (adr-20261130-forms-own-schema-editor)

## Phase 2 — Runtime

Goal: a flow can send a form and resume on submission end-to-end, across channels. Done
when: a contact opens the form via the Telegram `web_app` button or a hosted-page link,
submits it, and the flow session resumes exactly once past the `form` node with the
answers saved.

- [x] `forms-node-handler` — `FormNodeHandler` v1: `web_app` button for Telegram, plain link for other
  channels; saves answers to a `json`-typed `save_to` variable; handles `submitted` /
  `timeout`; deleting a form that a flow or an open session uses is refused (deletion is
  allowed today because nothing references forms yet)
- [x] `forms-submission-resume` — Submission endpoint and a separate resume path in `FlowEngine` (not through
  `MessageRouter`), using the same `(tenant, contact, assistant)` lock as inbound
  messages (after: `FormNodeHandler` v1 — there is nothing to resume from before a node
  sends the form)
- [x] Idempotency by submission id, so a repeat submission does not advance the session
  twice (after: submission endpoint and resume path — idempotency guards that exact
  code path)
- [x] `forms-timeout-sweeper` — Timeout sweeper modeled on `SubflowTimeoutSweeper`, moving the session down the
  `timeout` handle once the token's TTL expires
- [x] `forms-tma-real-schema` — The shared renderer for all 7 field types is done (`resources/js/shared/forms`,
  PR #593); the Mini App loads the real schema from the API instead of the hardcoded stub,
  and checks that the initData Telegram id matches the session's contact
- [x] `forms-hosted-page` — Hosted form page for non-Telegram channels (WhatsApp)
- [x] `forms-text-translation` — Label / placeholder / error text through the content translator chain; `value`
  stays language-agnostic

## Phase 3 — Authoring

Goal: an operator can build and wire a form without touching code. Done when: a form
created on the kit can be picked on a `form` node in the builder, and publishing a flow
rejects a `form` node that points at a form outside its own assistant.

- [x] `forms-editor-screen` — Own editor as a builder page plus the forms list on the kit, plus `FormPolicy` and
  its `Permission` (after: ui-foundation phase 2 — the screen is built on the kit, not Filament)
- [x] `forms-builder-config` — Builder `FormConfig.vue` override (form picker, `save_to`, field mapping), palette
  entry and `NodeIcon` (after: the form authoring screen — there is nothing to pick in the
  builder before a form can be authored)
- [x] `forms-publish-validation` — Publish-time validation that a `form` node references an existing form belonging
  to the same assistant (after: builder `FormConfig.vue` override — the check applies to
  the config that override produces)

## Phase 4 — Data

Goal: a submitted form becomes part of the contact record and the operator-visible
history, not just a flow variable. Done when: a submitted answer updates the mapped
contact field, appears in the transcript, and can be exported.

- [x] `forms-contact-mapping` — Field → `contact.*` mapping applied through `ContactWriterInterface`
- [x] `forms-file-field` — File answers ingested through `MediaIngestor`
- [x] `forms-transcript-record` — Submission recorded in the transcript as a system message
- [x] `forms-answers-export` — Export of form answers
- [ ] `form-builder-improvement-epic` — Form builder improvement epic filed: the owner's review notes on the first editor (#593) collected into a spec with its own roadmap, and that spec started as an epic (owner, 2026-12-02: the current editor is the base for phases 2–4; improving it is a separate epic) (after: the rest of this spec — the notes cover the editor as phases 2–4 leave it)

## Waves

1. Phase 1 — foundation (`Forms` domain, link token, initData HMAC, server-side
   validation): no runtime dependency on the other phases.
2. Phase 2 (runtime: node handler, resume path, sweeper, renderer, hosted page) and
   Phase 3 (authoring: kit screen, builder override, publish validation) — both
   depend only on the Phase 1 domain and token, not on each other; runtime touches
   `FlowEngine`/channel senders while authoring touches the kit screen/builder, so the two can
   proceed in parallel once Phase 1 lands.
3. Phase 4 — data integration, which needs the submission path and saved answers that
   only exist once Phase 2's runtime is in place.

<!--
Rules (jig-idea §8):
- An item is a finished slice that makes the product noticeably better, never a layer.
- A dependency without a one-line reason is not a dependency.
- A `task-id` appears when the item's task is filed; `[x]` is set when that task is closed.
- `fog:` items are not split or sized; they become real items once the fog lifts.
- No dates, no point estimates: order is the priority.
- `jig spec list` counts checkbox lines only: `[x]` done, a leading backticked task id
  followed by a dash (`—` or `-`) filed, a leading `fog:` fog. Keep waves as a numbered list.
-->
