---
id: adr-20261209-content-groups-shared-domain
type: adr
status: accepted
date: 2026-12-09
domains:
  - grouping
  - flow
  - forms
paths:
  - "app/Domains/Grouping/**"
  - "app/Infrastructure/Grouping/**"
  - "app/Domains/Flow/Grouping/**"
  - "database/migrations/tenant/*content_groups*"
summary: Why content groups left Flow for their own Grouping domain (ContentGroup), keep the stored permission and audit values, are joined by a nullable FK-less content_group_id on the member's table, and guard deletion through a GroupMembersInterface registry under a row lock
reviewed_at: 2026-12-09
---
# Content groups live in their own Grouping domain, know none of their members, and guard their deletion through a registry of member sources

Approved by the owner at the design gate of task `flow-groups-for-templates-and-forms` (all gate recommendations
taken, "Одобряю", 2026-12-09). Refines `adr-20261130-erasure-from-a-snapshot`, whose `flows` step still names "flow
groups": the step is unchanged in order, but the groups are now erased by Grouping, not Flow.

## Context

Flow groups (`FlowGroup`, table `flow_groups`, `flow_drafts.flow_group_id`) belonged to the Flow domain. The owner
decided (2026-12-02) that a group should order everything in the "Flows" section — flows, templates and forms. Forms
may not depend on Flow (`FormsBoundariesTest`: the runtime depends on Forms, never the other way), so a form could not
point at a model of the Flow domain. The group also had to keep refusing its own deletion while it still holds
records, without the group's domain knowing who files records in it.

## Decision

- **A domain of its own.** `app/Domains/Grouping` owns the model `ContentGroup` (table `content_groups`), its service
  (`ContentGroupService`: CRUD, audit, delete guard), `ContentGroupPolicy`, `ContentGroupNotEmptyException` and the
  erasure of a deleted assistant's groups (`ContentGroupEraser`). It depends on Assistant, Audit, Staff (the policy),
  the Tenancy contracts and Support, and on no domain whose records go into groups (`GroupingBoundariesTest`). Flow and
  Forms depend on Grouping.
- **Name.** `ContentGroup` / `content_groups`: what it groups is the assistant's content. Routes are
  `console.content-groups.*` (`…/content-groups`), translation keys `console.content_groups.*`; the old
  `/flow-groups` URLs answer 404 (the console is new, nothing stores them).
- **Stored values kept.** The permission value stays `manage_flow_groups` (the case is `ManageContentGroups`) and the
  audit keys stay `flow_group.created|updated|deleted` (the cases are `ContentGroup*`); their labels in
  `lang/*/staff.php` and `lang/*/audit.php` are still found under those keys, only their wording changed.
- **Membership.** A member's own table carries a nullable `content_group_id` column without a foreign key, written by
  the member's domain (`flow_drafts.content_group_id` today; forms next). The group does not know its members. A
  dangling id — a group deleted under a member, or by the residual race below — reads as "no group" wherever it is
  shown, sorted or filtered.
- **Delete guard.** `GroupMembersInterface` (in Grouping) is implemented next to each member's model
  (`App\Domains\Flow\Grouping\FlowGroupMembers`: kinds `flows` and `templates`, one `GROUP BY` per page of
  groups). `App\Infrastructure\Grouping\GroupingServiceProvider` tags each implementation `grouping.members` and
  builds Grouping's `GroupMembers` registry from the tag. A kind belongs to one source: two sources declaring the same
  kind, or a source counting under a kind it did not declare, is a `LogicException`, never a silent sum.
  `ContentGroupService::delete()` locks the group's row in a transaction, asks the registry, throws
  `ContentGroupNotEmptyException` when anything is counted, and otherwise deletes and records the audit entry; a group
  already gone at the lock is `ModelNotFoundException` (404; a bulk delete counts it neither deleted nor blocked). A
  member is filed without locking the group, so a record filed at the moment of the delete is not stopped: the lock
  narrows that race and the leftover id is a dangling id as above.
- **Erasure.** The `flows` step of the assistant erasure erases the drafts first and then the groups through
  `ContentGroupEraser::eraseForAssistant()`; the orphan sweep erases a group whose assistant is gone unless the
  registry still counts members in it (anti-join on `content_groups.assistant_id`, in the tenant).
- **Migration.** One tenant migration renames `flow_groups` to `content_groups` and `flow_drafts.flow_group_id` to
  `content_group_id`, with their indexes, in both directions; rows and bindings are kept.

## Alternatives

- Keeping the group in Flow and letting Forms store a bare uuid: Forms could neither show the name nor check the group
  without Flow, which breaks the boundary in substance.
- `Shared`: holds base concerns, no domain logic. `Assistant`: would grow a CRUD screen, an audit trail and a guard that
  are not about the assistant. A bare `Group` / `groups`: collides with `ContactGroup`.
- A foreign key `ON DELETE RESTRICT` from every member table instead of the registry: needs a clean-up of ids already
  dangling, puts foreign keys from other domains into Grouping's table, answers with a `QueryException` to recognise,
  and gives no counts for the groups screen, so the registry would be needed anyway. It may be added on top later.
- `ON DELETE SET NULL` (deleting a group ungroups its members): changes the decided "a group that holds records cannot
  be deleted".
- The guard in the consuming controllers: any other path to `delete()` would bypass it.
- Renaming the permission value and the audit keys: an audit key is never renamed
  (`adr-20261111-audit-log-explicit-recording`), and the permission would need a rewrite of `permissions` and of every
  API token's `abilities`, with no gain for the user.

## Consequences

- A new member kind is one `GroupMembersInterface` implementation in its domain and one line in
  `GroupingServiceProvider`; Grouping does not change. A host that builds its own provider list (the SaaS shell) must
  load `App\Infrastructure\Grouping\GroupingServiceProvider`, or deleting and erasing groups fail to resolve
  `GroupMembers`.
- The audit history mixes names for one field. Entries `flow.created|updated|deleted` written before the rename carry
  the change key `flow_group_id`, newer ones `content_group_id`; the activity log shows the keys as stored. Entries
  `flow_group.*` written before the rename name the removed class `App\Domains\Flow\Models\FlowGroup` in
  `subject_type`; their `subject_id` and `subject_label` still identify the group.
- Rolling back needs the migration's `down()` (it restores the table, column and index names); the stored permission
  and audit values need nothing.
