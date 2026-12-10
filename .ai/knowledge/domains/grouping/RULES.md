---
id: rule-grouping
type: rule
status: active
summary: A group never knows its members; membership is an FK-less nullable content_group_id on the member's table; deletion guarded by the GroupMembers registry under a row lock; one source per member kind; stored permission and audit values never renamed
domains:
  - grouping
topics: []
load: domain
requires: []
paths:
  - "app/Domains/Grouping/**"
  - "app/Infrastructure/Grouping/**"
reviewed_at: 2026-12-09
---
# Grouping rules

## Invariants

- **A group does not know its members.** Grouping never imports a member's domain (Flow, Forms, …); members register
  through `app/Infrastructure/Grouping`. Why: Forms may not depend on Flow, and both must be able to file records in the
  same group. Enforced: `tests/Architecture/GroupingBoundariesTest.php`.
- **Membership is a nullable `content_group_id` on the member's own table, with no foreign key.** The member's domain
  writes it; Grouping's table takes no foreign keys from other domains. A dangling id (group deleted, or the race
  below) reads as "no group" in every list, sort and filter — never an error.
- **A group that holds records is not deleted.** `ContentGroupService::delete()` locks the group's row in a
  transaction, asks `GroupMembers` for its counts and throws `ContentGroupNotEmptyException` when any is non-zero; a
  group already gone at the lock throws `ModelNotFoundException`. The guard lives in the service, so no path to a
  delete bypasses it. A member is filed without locking the group: the lock narrows that race, it does not close it.
- **Every query is bounded by tenant (and, for reads and writes from the console, by the current assistant).** A
  group of another assistant or tenant is "not found", never "forbidden". No global scope does this implicitly.

## Rules

- **A member kind belongs to exactly one source.** `GroupMembersInterface::kinds()` declares a source's kinds;
  `GroupMembers` throws a `LogicException` naming both classes when two sources declare one kind, and when a source
  counts under a kind it did not declare — otherwise unrelated counts would add up silently.
- **A new member kind** is an implementation of `GroupMembersInterface` next to the member's model (one grouped query
  per page of groups, bounded by tenant) and one line in `GroupingServiceProvider`. Grouping does not change.
- **A member list reads its group column through `MemberGroupColumn`** (the group's name as `group_name`, the filter by
  group, rows gathered under their groups), and its console request validates the column with `ContentGroupRules`.
  Why: a dangling id must read as "no group" in every list at once; one copy of the raw `EXISTS`/`CASE` SQL keeps the
  lists from drifting. The console's group filter and "show by group" switch are one component,
  `resources/js/pages/Console/ContentGroups/GroupListControls.vue`.
- **The stored values are never renamed:** the permission `manage_flow_groups` and the audit keys `flow_group.*`
  (`adr-20261111-audit-log-explicit-recording`). Case names and labels may change; the value is what tokens, roles and
  the audit log store.
- **Erasure order:** a deleted assistant's groups are erased after the records filed in them
  (`ContentGroupEraser::eraseForAssistant()` after Flow's drafts; forms follow their assistant's row by foreign-key
  cascade, so their dangling `content_group_id` lives only until then); the orphan sweep skips a group the registry still
  counts members in, and proves an orphan only by an anti-join on `assistants`, in the tenant.
