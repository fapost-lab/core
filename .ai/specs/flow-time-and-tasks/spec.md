# Flow time and tasks — processes with people in the messenger

Summary: The flow engine learns time (typed contact fields, time zones, scheduled and recurring flow starts with
cancellation keys, business hours), a staff channel to the tenant's own people, and tasks for people with
escalation — so processes whose steps are done by people in a messenger can be built on Core.

Depth: normal — the direction was settled in the positioning conversation before the spec; two rounds plus the
independent failure hunt were enough, and the hunt's findings changed the design.

## Idea

In the owner's own words (2026-12-09), after the question of where the engine wins:

> «Ну из того что я понял, нам нужно сначала усилить ядро, как ты писал работа с датой и временем и т.д»

> «У нас был случай, когда нужно было запускать новый флоу через какое-то время или запустить напоминание каждому
> пользователю в свое время и свое флоу.»

> «Наш кейс был связан со встречами, когда мастер выезжал к клиенту и ему напоминалось куда и к кому у него наряд.
> […] У нас это был отдельный бот для мастеров.»

On the staff link: «связать Стафа с телегой нужно однозначно, вопрос только как это делать легко и просто».
On the staff bot: «Если саас то бот платформы, если селфхост то свой бот».

Context: automation grows in depth — processes with a person in a chat — not in breadth. Connectors to arbitrary
systems belong to n8n (task `n8n-integration`); a process builder (a state machine) comes later, as a Solution on
top of this spec. FaPost does not compete with process engines such as Corezoid.

## Goal and problem

- Who is worse off without this, and how: a tenant that runs field work (masters, couriers) or approvals cannot build
  it on FaPost today. `delay` waits a fixed number of seconds only; a long wait parks the contact's session, so the
  contact gets the busy reply for days; there is no time zone for a tenant or a contact; contact attributes are free
  JSON, so nothing can be "24 hours before `booking_at`"; `ask_person` asks one contact and ends with `timeout`, its wait
  capped by an automation run's 24-hour deadline; staff of the tenant are reached only through the admin's bell.
- What is true when the work is done: a CRM creates a work order, schedules through the API a reminder to the master in
  the masters' bot an hour before the visit, with the address and the client; moving the order moves the reminder;
  every morning each master gets the day's orders in their own time zone; a manager approves a request from Telegram,
  and an unanswered task escalates to the next person.

## Stress test

- Hidden assumptions — "this holds only if …":
  - a scheduled start is delivered only if it gets its own rules — reusing the contact start of `start_flow` would skip
    it whenever the contact is busy, end a live conversation, lose it while the flow is switched off, or refuse it at
    the plan limit;
  - "relative to a field" stays right only if the schedule is recomputed when the field changes, and only if contact
    fields are written atomically (today `ContactService::updateAttributes` and the flow's `ContactWriter` both
    read-modify-write the whole `attributes` JSON);
  - a multi-day task survives only if it lives outside the run's park (`adr-20261119-automation-run-deadline`,
    `adr-20261123-ask-person-question-outside-the-run` D-3).
- The main trade-off: Core grows a scheduling store, a staff channel and a task entity, in exchange for processes that
  no connector-centric tool (n8n, Make) handles well — long, per-person, stateful waits on a human in a chat.
- The weakest point: the SaaS platform bot is one failure domain for every tenant — one token, one webhook, one
  Telegram rate budget; spam reports or a ban silence every tenant's staff channel at once.
- Failure modes — cause, what breaks, the signal that shows it (independent failure hunt, 2026-12-09):
  - Night sends deferred to the opening of business hours land in one minute → the per-trigger rate breaker pauses the
    trigger (only a person lifts it) and Telegram answers 429 → a paused trigger every morning, 429s in the sender log.
  - Cancel by key loses a race with a start already claimed; a key with no flow scope cancels another flow's start;
    goals that stop only running sessions let a future scheduled start restart a nurture after a purchase → a reminder
    for a cancelled order, nurture messages after "bought".
  - The staff channel does not fit `Channel` (`assistant_id` NOT NULL, counted in the channel limit) nor
    `MessageRouter` (needs an assistant and a contact), and `FlowQuestions::receivePress` decides only for a contact →
    staff presses that do nothing, a staff message in a customer conversation.
  - A group upgraded to a supergroup changes its `chat_id` (`migrate_to_chat_id`); the bot can be removed; presses of
    unlinked members are ignored silently → "chat not found" errors, tasks escalating although people pressed.
  - Customer data in task texts lands in Telegram: it cannot be recalled on erasure (`adr-20261130-erasure-from-a-snapshot`)
    and every group member reads it → erasure requests that cannot be completed.
  - The landlord table of staff links has no FK to tenant rows and no shared transaction; unlinking only on
    deactivation misses deletion, role removal, a stopped or deleted tenant → former staff still get tasks and press.
  - No tenant time zone exists today (UTC everywhere); free strings in `attributes`; segments compare attributes as
    text (`ContactSegmentResolver`); DST is handled only in `ScheduleClock` → messages at 3 a.m. local, reminders off by
    an hour around DST, segments silently empty after typing.
  - A long `delay` until a date parks the contact (busy reply), pins the session's `flow_definition_id` to an old
    version and rests on one delayed job → busy replies mid-wait, old logic after a republish.
- Other shapes considered, and why this one: a long `delay` instead of a scheduled start (parks the contact, pins old
  versions); sending to staff through the customer bot (mixes the two audiences and makes staff contacts); raising the
  run deadline for everyone (weakens runaway-run detection); porting a Corezoid client with State Diagrams and Code nodes
  (not our market). The chosen shape keeps waits out of sessions: scheduled starts and tasks are records of their own.

## Scope and non-goals

- In scope: typed contact fields and the field-change event; tenant and contact time zones; `delay` until a time;
  scheduled and recurring flow starts with data and cancellation keys, from a node and from the tenant API; business
  hours with spreading and rate-limited sending; the staff channel seam, linking, operator and limit notifications;
  tasks for people (staff roles or contact groups) with escalation and approval rules; role groups in Telegram; flow
  starts on a field change and goals.
- Not doing: connectors to outside systems (n8n's job, task `n8n-integration`); a process builder or state machine in
  Core (later, a Solution on top); a code node; high-throughput ETL; porting processes from Corezoid; the SaaS platform
  bot itself (a task in the SaaS repository after phase 2).

## Decisions

- Anchor scenario: a CRM schedules through the API a reminder to a master in the masters' own bot an hour before a
  work order, with the order's data and key `order:<id>`; a moved order moves the reminder; every morning each master
  gets the day's list. The approval of a request by a manager anchors phase 3.
- Two kinds of people: a **staff member** is an admin user (operator, manager), reached through the staff channel; a
  **field performer** (master, courier, contractor) is a contact of a dedicated assistant with its own bot — a scheduled
  start may address a contact of any assistant of the tenant.
- Scheduled starts replace long waits — rejected: a long `delay`, because it parks the contact for weeks (busy reply)
  and pins an old flow version. `delay` until a time is capped at 24 hours; longer waits are refused at publish with a
  hint to use a scheduled start.
- A scheduled start has its own delivery rules: a busy contact postpones it (up to a limit) and never ends a live
  conversation; a start that did not happen is visible in the admin with its reason; its cancellation key is scoped to
  the flow; it carries data (size-limited); its time comes from an absolute value, from the data, or from a contact
  field, in the addressee's time zone; it may carry a recurrence rule (daily / weekdays / weekly at HH:MM) cancelled by
  the same key — rejected: a flow rescheduling itself at its end, because a broken run silently ends the chain and the
  recurrence is invisible as such.
- Scheduling, rescheduling and cancelling by key are available from a flow node and from the tenant API (`api/v1`,
  tenant API tokens) — the API is also the first brick for `n8n-integration`.
- A field-bound schedule stores the binding, not the computed time, and is recomputed on the field-change event, which
  therefore ships in phase 1; contact field writes become atomic.
- Typed contact fields are the first item of phase 1 — rejected: a separate spec, because without them phase 1 gives
  only absolute dates.
- Time zone: the tenant has one; a contact may override it (from an answer or a field), else inherits the tenant's; no
  guessing from the channel. Existing tenants get UTC and an admin reminder until they set one; DST follows the zone.
- Business hours: sends deferred to the opening are spread over a window and go through a rate-limited queue, as
  broadcasts do.
- Staff channel: a seam in Core; self-hosted uses the tenant's own staff bot, SaaS replaces it with the platform bot —
  either/or by installation type, never the tenant's choice — rejected: the customer bot for staff, because it mixes
  the audiences and makes staff contacts. The SaaS platform bot is a task in the SaaS repository; the seam passes a
  press to Core as (tenant, staff member), never as a raw Telegram update, because the platform bot's webhook lives on
  the landlord host and routes through a landlord link table, accessed only through Tenancy.
- The staff channel is an entity of its own, not a `Channel`: outside the channel limit and outside `MessageRouter`.
- Staff are not contacts (contact limits, segments, broadcasts). Linking is a deep link with a single-use token valid
  10 minutes from the staff profile; links are removed on every way out — suspension, deletion, role removal, a
  stopped or deleted tenant; a stopped tenant's presses are answered "unavailable".
- Without a staff channel, tasks and notifications stay in the admin, and publishing a flow with a role task warns.
- First uses of the staff channel: operator notifications (today only the bell) and limit notifications of
  `tenant-quotas` (today panel and mail). The idea draft `notification-bot` is folded into this spec.
- Tasks are records of their own with their own lifetime and escalation, extending what `flow_questions` does — rejected:
  raising the automation run deadline for everyone. A short task may be awaited by the flow; a long one is placed and
  the flow ends, and the event "task completed" starts the continuation.
- A task's assignee is a staff role (or round-robin within it) or a contact group (`ContactGroup`); approval is "any of"
  or "all".
- Task templates carry minimal data by default (a name and the gist, details behind an admin link); that a message sent
  to Telegram cannot be erased is stated in the documentation; role groups are only staff groups.
- No epic: every phase is useful on its own and merges piece by piece. Phases 1 and 2 are independent.
- Rejected: porting a client from Corezoid — FaPost does not compete with process engines.

## Open questions

- The limit of a busy postponement and of scheduled-start data size — decides the scheduled-start item.
- Whether a recurring start may be stopped by the contact themselves (an unsubscribe command) and how — decides the
  recurrence item.
- How the "today's orders" list gets its data: passed in by the CRM through the API, or fetched by the flow with a
  `call` — decides the anchor scenario's design, not the engine.

## Set aside

- Platform announcements through the bot (who writes them, how they reach every install) — set aside: a distribution
  question, not a flow one; carried over from the `notification-bot` draft.
- A process builder (state machine) as a Solution on `@fapost/ui` — set aside until the engine pieces here exist.
- Integration with n8n — filed as task `n8n-integration`.
- unexplored: tasks for people as the base of SLA and overdue reports in `operator-insights`.
- unexplored: `dacha-cooperative` plans reminders — a natural early consumer of phase 1.

## Assumptions left untested

- That the anchor scenarios (masters' reminders, approvals) are what clients need beyond the owner's past case —
  taken at normal; tested by the first client rollout on phase 1.
- That a 24-hour cap on `delay` until a time fits real flows — taken at normal; tested by flows on the bare Core stand
  and the first rollout.
