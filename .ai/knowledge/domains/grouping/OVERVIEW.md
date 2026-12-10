---
id: domain-grouping
type: domain
status: active
summary: "Content groups an assistant's flows, templates and forms are filed in: the model, its service and policy, the member registry behind the delete guard, and their erasure; Grouping knows none of its members"
domains:
  - grouping
topics: []
load: domain
paths:
  - "app/Domains/Grouping/**"
  - "app/Infrastructure/Grouping/**"
  - tests/Architecture/GroupingBoundariesTest.php
reviewed_at: 2026-12-09
---
# Grouping

## Responsibility

Content groups an assistant's staff file the section's content in — flows, templates and forms
(`adr-20261209-content-groups-shared-domain`). The domain owns:

- `Models/ContentGroup` (tenant table `content_groups`, one assistant of one tenant);
- `Services/ContentGroupService` — the list query, options for a select, create/update/delete with their audit entries
  (keys `flow_group.*`, kept from before the move), and the delete guard;
- `Services/GroupMembers` — the registry that asks every `Contracts/GroupMembersInterface` how many records each group
  holds, folded into `DTOs/GroupMemberCounts`; the same answers fill the groups screen's counters;
- `Policies/ContentGroupPolicy` (permission `ManageContentGroups`, stored value `manage_flow_groups`), found by policy
  auto-discovery;
- `Retention/ContentGroupEraser` — erases a deleted assistant's groups and the orphan groups an earlier deletion
  missed.

A group does not know its members. A member's own table carries a nullable `content_group_id` without a foreign key,
written by the member's domain.

## Boundaries

- Grouping depends on Assistant (model, current assistant), Audit, Staff (the policy), the Tenancy contracts and
  Support — on no domain whose records go into groups (`tests/Architecture/GroupingBoundariesTest.php`).
- Flow and Forms depend on Grouping: they read `ContentGroup` and implement `GroupMembersInterface` next to their
  own model (`App\Domains\Flow\Grouping\FlowGroupMembers`, kinds `flows` and `templates`;
  `App\Domains\Forms\Grouping\FormGroupMembers`, kind `forms`).
- `app/Infrastructure/Grouping/GroupingServiceProvider` is the seam: it tags each member source `grouping.members` and
  builds the registry from the tag. Core lists it in `bootstrap/providers.php`; a host with its own provider list must
  load it too.
- `app/Infrastructure/Erasure` calls `ContentGroupEraser` after Flow's drafts are erased (assistant erasure, `flows`
  step) and in the orphan sweep.

Not to be confused with `ContactGroup` (contacts) or with a Solution's node palette groups.

## Entry points

- `app/Http/Controllers/Console/ContentGroupController.php` and `resources/js/pages/Console/ContentGroups/` — the
  console screen (`console.content-groups.*`), including the inline "new group" dialog of a flow's form.
- `app/Domains/Grouping/Services/ContentGroupService.php` — every write.
- `app/Infrastructure/Grouping/GroupingServiceProvider.php` — adding a member kind.
