---
id: convention-queues
type: convention
status: active
domains: []
paths:
  - "app/Jobs/**"
  - config/horizon.php
  - config/queue.php
  - "app/Domains/Broadcasting/**"
  - "app/Domains/Messaging/**"
  - "app/Domains/Forms/Jobs/**"
summary: Queues are split by purpose (flow.execution, messaging.*, scheduled.triggers, sync.external); rate limits and backpressure are preventive, not reactive.
reviewed_at: 2026-12-11
---
# Messaging and queues

<!-- A stable engineering practice: what we do, one example, and the reason it holds. -->

## Practice

Queues are not mixed by purpose. Each queue name carries exactly the kind of work its name
says:

```
flow.execution        - inbound processing and the execution pipeline
messaging.transactional - replies in an active dialogue
messaging.broadcast    - low-priority broadcasts / fan-out
messaging.system       - service notifications
messaging.logging      - conversation capture, written outside the delivery path
scheduled.triggers     - event trigger fan-out (schedule slots are claimed by a minute command; their runs go to flow.automations)
flow.automations       - automation runs: their start and each execution segment
data.erasure           - erasing a deleted contact's, assistant's or channel's data, segment by segment
data.export            - building a workspace data export, one long job per export
sync.external          - external synchronisations
```

A job sets its queue explicitly with `$this->onQueue('...')` (or `->onQueue()` on the pending
dispatch) in its constructor — never the Horizon `default` queue for real work. Provider rate
limits and backpressure are preventive: a job that fans out to an external provider checks and
throttles before it sends, it does not wait to react to a provider error.

`sync.external` is reserved on purpose: Horizon's `medium` supervisor in
`config/horizon.php` already listens on it and the published docs describe it, but no job
dispatches to it yet. Keep the supervisor listening and the queue name reserved rather than
repurposing it for something else.

## Example

Queue assignment by purpose, as it exists in the codebase today:

- `flow.execution`: `app/Jobs/Flow/ResumeDelayedFlowSessionJob.php`,
  `app/Jobs/Flow/ResumeTimedOutSendMessageNodeJob.php`, `ExpireOperatorRequestJob.php`,
  `ContinueAfterOperatorRequestJob.php`, `ContinueAfterFlowQuestionJob.php`, `ContinueAfterFormSubmissionJob.php`, and the
  webhook controller's initial
  dispatch (`app/Domains/Webhook/Http/WebhookController.php`). Flow replies are sent inline inside
  these jobs, not through a separate queue.
- `messaging.transactional`: reserved like `sync.external` — no job targets it. A reply delivered
  out of band (outside the `flow.execution` job that produced it) is what it is kept for.
- `messaging.broadcast`: `app/Domains/Broadcasting/Jobs/RunBroadcastJob.php` and
  `SendBroadcastRecipientJob.php`.
- `messaging.system`: `app/Jobs/Messaging/SyncChannelWebhookJob.php`,
  `app/Jobs/Flow/SendOneTimeCodeJob.php` (the encrypted one-time code of an `auth_request` node),
  `app/Domains/Staff/Jobs/SendStaffNotificationJob.php`,
  `app/Domains/Staff/Jobs/SendLimitNoticeJob.php`,
  `app/Domains/Staff/Jobs/SendPasswordResetEmailJob.php` (the console's password reset link; the link is built in the
  request, the job only sends),
  `app/Domains/Staff/Jobs/SendWorkspaceExportNoticeJob.php` (a workspace data export is ready or failed; keeps running
  while the tenant is stopped),
  `app/Jobs/Flow/NotifyTriggerPausedJob.php` (a trigger the run rate breaker paused),
  `app/Domains/Conversation/Jobs/NotifyOperatorRequestJob.php`,
  `app/Jobs/Media/CleanupSoftDeletedMediaJob.php`,
  `app/Domains/Forms/Jobs/PruneFormUploadsJob.php` (hourly, every active tenant: unclaimed form uploads whose link is
  over) and `DeleteFormFilesJob.php` (a deleted form's files, after the commit; postponed while its tenant is
  stopped), and the broadcast job of
  `app/Domains/Flow/Live/FlowActivityChanged.php` (live updates of the sessions and flow log screens). Its cost
  is bounded on purpose: none without a delivering broadcaster, none while no screen watches the assistant, and at
  most one job per assistant per 2 seconds otherwise (`FlowActivityNotifier`).
- `messaging.logging`: `app/Domains/Conversation/Jobs/PersistConversationMessageJob.php`,
  `FetchConversationMediaJob.php`, `UpdateConversationDeliveryStatusJob.php`.
- `scheduled.triggers`: `app/Jobs/Flow/StartFlowFromEventJob.php`, `DispatchFlowTriggerEventJob` and `StartFlowForContactJob`
  (queued through `app/Domains/Flow/Events/QueuedFlowTriggerEventPublisher.php`), and `FireRegisteredTriggerJob`
  (queued through `app/Domains/Flow/TriggerTypes/QueuedTriggerFirer.php`).
- `flow.automations`: `app/Jobs/Flow/StartAutomationRunJob.php` and `ContinueAutomationRunJob.php` (an automation
  run's delay wake-up stays on `flow.execution` and runs at most one segment there), served by the
  `automations` supervisor on `redis`. Their 60 s timeout stays below the connection's `retry_after` (90 s) — a
  segment reserved twice would repeat its `call`s — and the segment budget (at most 30 s) leaves room for the slowest
  node under it (`adr-20261118-segmented-automation-runs`, `HorizonAutomationsSupervisorTest`).
- `data.erasure`: `app/Infrastructure/Erasure/Jobs/EraseOwnerDataJob.php` on the default connection, served by the `low`
  supervisor: 60 s timeout, a 75 s lease between it and `retry_after` (90 s), a 40 s segment budget, one queued job per
  erasure (`ShouldBeUniqueUntilProcessing`) (`adr-20261130-erasure-from-a-snapshot`).
- `data.export`: `app/Infrastructure/DataExport/Jobs/BuildWorkspaceExportJob.php` and `PruneWorkspaceExportsJob.php`
  on `redis-long`, served by their own one-process `exports` supervisor (timeout 1500 s, below the connection's
  `retry_after` of 1800 s, `tries` 1): a build writes one archive in one worker's staging directory and cannot move
  between workers, and the prune clears that worker's stale staging directories (`adr-20261210-workspace-data-export`).
- `tenancy.decommission`: `app/Domains/Tenancy/Jobs/DecommissionTenantJob.php`, on the `redis-long` connection
  (`retry_after` 1800 s above the job's 1500 s timeout) and its own one-process `removal` supervisor: removing a
  tenant drops a schema and deletes media, and must neither be re-reserved mid-run nor hold up messaging.

Preventive backpressure: `RunBroadcastJob` counts the depth of `messaging.broadcast`
(`Queue::size()`) before creating any recipient rows and, above
`BACKPRESSURE_QUEUE_THRESHOLD`, re-dispatches itself with a delay instead of enqueueing a
large fan-out on top of an already-deep queue — the check runs before work is committed, not
after a provider starts rejecting sends.

`config/horizon.php`'s `defaults` groups queues into `high`/`medium`/`low` supervisors by
latency sensitivity (`flow.execution` and `messaging.transactional` on `high`;
`sync.external` and `scheduled.triggers` on `medium`; `flow.automations` on its own `automations`;
the broadcast/system/logging queues on `low`), which is a capacity policy layered on top of the purpose split above, not a
replacement for it.

## Rationale

`tests/Architecture/MessagingBoundariesTest.php` enforces that the Flow domain does not depend
on messaging provider implementations, but the queue-per-purpose split itself is review-only —
there is no test that a job landed on the "right" queue name. Mixing purposes on one queue lets
a burst of low-priority broadcast fan-out delay a transactional reply, or lets a slow external
sync starve inbound flow execution, because Horizon balances within a queue, not across
unrelated work sharing one. Naming the queue after its purpose keeps that a capacity-planning
decision (how many processes on `high`) instead of a correctness one (which job blocks which).
