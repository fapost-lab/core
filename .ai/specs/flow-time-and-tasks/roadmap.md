# Roadmap — Flow time and tasks

Destination: a master gets a reminder about a work order in the masters' bot at the right local time, scheduled and
moved by a CRM through the API, and a manager approves a request from Telegram with escalation — all on Core alone.

## Phase 1 — Time

Goal: flows can act at a time that depends on the contact and the data, without parking anyone. Done when: the anchor
scenario works end to end on the bare Core stand — a reminder scheduled through the API reaches a master's bot an hour
before the order in the master's time zone, moves with the order, and a morning list arrives every day.

- [ ] Typed contact fields — a field schema (date, number, text, …) with atomic writes, a field-change event, and
  segments comparing typed values
- [ ] Time zones — a tenant time zone (existing tenants get UTC and an admin reminder), a contact override, expressions
  and templates rendering in the addressee's zone (after: Typed contact fields — the contact's zone is a field)
- [ ] `delay` until a time — absolute or from data, capped at 24 hours, longer waits refused at publish with a hint
  (after: Time zones — "until 9:00" needs a zone)
- [ ] Scheduled flow starts — a record with flow, addressee (a contact of any assistant), time, data and a flow-scoped
  cancellation key; own delivery rules (postpone when busy, never end a live conversation, a missed start visible in
  the admin); schedule, reschedule and cancel from a node and from the tenant API (after: Time zones — times resolve in
  the addressee's zone)
- [ ] Field-bound and recurring starts — a schedule bound to a contact field, recomputed on change; a recurrence rule
  (daily / weekdays / weekly at HH:MM) cancelled by the same key (after: Scheduled flow starts — both extend its record;
  Typed contact fields — the binding needs the field-change event)
- [ ] Business hours — a tenant's hours; sends falling outside move to the opening, spread over a window and sent
  through a rate-limited queue (after: Time zones — hours are local)

## Phase 2 — Staff channel

Goal: the tenant's staff are reachable in Telegram without becoming contacts. Done when: an operator links Telegram from
the profile in one click and gets "a contact is waiting for an operator" there; a removed staff member stops getting it.

- [ ] Staff channel seam and the tenant's own bot — a Foundation-level seam with Core's default (the tenant's staff
  bot, an entity outside `Channel`, the channel limit and `MessageRouter`); a press reaches Core as (tenant, staff member)
- [ ] Linking staff to Telegram — a deep link with a single-use 10-minute token from the profile; unlink from the
  profile and on suspension, deletion, role removal, a stopped or deleted tenant (after: Staff channel seam — the link
  is made through it)
- [ ] Notifications to staff — operator notifications and the limit notifications of `tenant-quotas` also go to the
  staff channel (after: Linking staff to Telegram — notifications need a linked person)
- [ ] fog: the SaaS platform bot — a task in the SaaS repository; its landlord link table and routing depend on the
  seam as built

## Phase 3 — Tasks for people

Goal: a flow can hand work to a person and continue by their decision, however long it takes. Done when: a request
waits for a manager's approval in Telegram, escalates to the next one after the timeout, and the flow continues on
"approved" days later.

- [ ] Tasks as records — a task entity with its own lifetime, assignee (a staff role, round-robin within it, or a
  contact group), escalation chain and "any of" / "all" approval; a short task awaited by the flow, a long one
  continued by the "task completed" event; minimal-data templates (after: Staff channel seam — staff assignees are
  reached through it)
- [ ] Task lists — open tasks in the admin and `/tasks` in the staff bot (after: Tasks as records — they list its rows)

## Phase 4 — Role groups

Goal: a task can go to a team at once. Done when: a task posted to a staff group is taken by the first linked member with
the role, and a press by anyone else gets an answer and changes nothing.

- [ ] Role groups in Telegram — a role bound to a staff group; first press takes the task, counted only for a linked
  staff member with the role; supergroup migration and a removed bot handled; unlinked presses answered (after: Tasks
  as records — the group receives tasks; Linking staff to Telegram — a press is checked against links)

## Phase 5 — Changes and goals

Goal: flows react to what changes about a contact and stop when their purpose is met. Done when: setting a field starts
a flow, and reaching a goal ends the contact's running nurture and cancels its scheduled starts.

- [ ] Field-change trigger — a flow starts when a typed field changes (tag starts exist already) (after: Typed contact
  fields — the event comes from there)
- [ ] Goals — a goal stops a contact's running flows and cancels their scheduled starts (after: Scheduled flow
  starts — goals cancel its records)

## Waves

1. Typed contact fields; Staff channel seam and the tenant's own bot
2. Time zones; Linking staff to Telegram; Field-change trigger
3. `delay` until a time; Scheduled flow starts; Business hours; Notifications to staff
4. Field-bound and recurring starts; Tasks as records; Goals
5. Task lists; Role groups in Telegram

<!--
Rules (jig-idea §8):
- An item is a finished slice that makes the product noticeably better, never a layer.
- A dependency without a one-line reason is not a dependency.
- A `task-id` appears when the item's task is filed; `[x]` is set when that task is closed.
- `fog:` items are not split or sized; they become real items once the fog lifts.
- No dates, no point estimates: order is the priority.
- `jig spec list` counts checkbox lines only: `[x]` done, a leading backticked task id
  followed by a dash (`—` or `-`) filed, a leading `fog:` fog. Keep waves as a numbered list.
- A wave entry names an item by its title (the text before its first ` — `) or its task id,
  entries separated by `;` — `jig spec plan` reports an entry that names no item or several.
-->
